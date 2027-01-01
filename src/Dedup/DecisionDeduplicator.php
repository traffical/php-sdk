<?php

declare(strict_types=1);

namespace Traffical\Dedup;

use Traffical\Engine\Strings;
use Traffical\Support\Json;
use Traffical\Types\DecisionMetadata;
use Traffical\Types\DecisionResult;
use Traffical\Types\LayerResolution;

/**
 * Pure decision deduplication. Tracks which outcomes have been seen for a unit
 * to avoid sending duplicate decision events. Port of the core-ts
 * DecisionDeduplicator (in-memory, per process; under PHP-FPM this is
 * per-request unless backed by a shared store).
 */
final class DecisionDeduplicator
{
    private const DEFAULT_TTL_MS = 3600_000;
    private const DEFAULT_MAX_ENTRIES = 10_000;
    private const CLEANUP_THRESHOLD = 0.2;

    /** @var array<string, float> key -> timestamp (ms) */
    private array $seen = [];
    private float $lastCleanup;

    public function __construct(
        private readonly int $ttlMs = self::DEFAULT_TTL_MS,
        private readonly int $maxEntries = self::DEFAULT_MAX_ENTRIES,
    ) {
        $this->lastCleanup = self::nowMs();
    }

    /**
     * Generates a stable hash string for the outcome of a decision: the values,
     * and which policy and allocation they came from.
     *
     * The values alone are not enough. A control group usually has the values
     * that applied before the experiment, so its first decision would look like
     * a repeat and never be sent, while the other groups are counted.
     *
     * For a policy that decides with a probability, the probability and the
     * context it logs are part of the outcome, because that is what it learns
     * from. Layers that were not requested are not: the decision is not about
     * them.
     */
    public static function hashDecision(DecisionResult $decision): string
    {
        $values = self::hashAssignments($decision->assignments);
        $layers = array_filter(
            $decision->metadata->layers,
            static fn (LayerResolution $layer): bool => $layer->policyId !== null && $layer->attributionOnly !== true,
        );
        if (count($layers) === 0) {
            return $values;
        }

        $allocations = [];
        $hasProbability = false;
        foreach ($layers as $layer) {
            $hasProbability = $hasProbability || $layer->probability !== null;
            $allocations[] = implode(',', array_map(self::describeValue(...), [
                $layer->layerId,
                // Only set if the layer has a unit of its own.
                $layer->unitKeyValue,
                $layer->policyId,
                $layer->allocationKey ?? $layer->allocationName,
                $layer->probability,
                $layer->modelVersion,
            ]));
        }
        sort($allocations, SORT_STRING);

        return implode("\n", [$values, ...$allocations, self::describeContext($decision->metadata, $hasProbability)]);
    }

    /**
     * Generates a stable hash string for assignment values (sorted keys). This
     * does not identify a decision, see {@see hashDecision()}.
     *
     * @param array<string, mixed> $assignments
     */
    public static function hashAssignments(array $assignments): string
    {
        $keys = array_keys($assignments);
        sort($keys);

        $parts = [];
        foreach ($keys as $key) {
            $value = $assignments[$key];
            $valueStr = is_array($value)
                ? Json::encode($value)
                : self::scalarToString($value);
            $parts[] = $key . '=' . $valueStr;
        }

        return implode('|', $parts);
    }

    public static function createKey(string $unitKey, string $decisionHash): string
    {
        return $unitKey . ':' . $decisionHash;
    }

    /**
     * Returns true if this decision is new (and marks it), false if duplicate
     * within the TTL window.
     */
    public function checkAndMark(string $unitKey, string $decisionHash): bool
    {
        $key = self::createKey($unitKey, $decisionHash);
        $now = self::nowMs();
        $lastSeen = $this->seen[$key] ?? null;

        if ($lastSeen !== null && $now - $lastSeen < $this->ttlMs) {
            return false;
        }

        $this->seen[$key] = $now;
        $this->maybeCleanup($now);

        return true;
    }

    public function clear(): void
    {
        $this->seen = [];
    }

    public function size(): int
    {
        return count($this->seen);
    }

    private function maybeCleanup(float $now): void
    {
        $shouldCleanup = ($now - $this->lastCleanup) > $this->ttlMs * self::CLEANUP_THRESHOLD
            || count($this->seen) > $this->maxEntries;
        if (!$shouldCleanup) {
            return;
        }

        $this->lastCleanup = $now;
        foreach ($this->seen as $key => $timestamp) {
            if ($now - $timestamp >= $this->ttlMs) {
                unset($this->seen[$key]);
            }
        }

        if (count($this->seen) > $this->maxEntries) {
            asort($this->seen);
            $excess = count($this->seen) - $this->maxEntries;
            $this->seen = array_slice($this->seen, $excess, null, true);
        }
    }

    /**
     * What the policies that decide by context saw, apart from the probability.
     */
    private static function describeContext(DecisionMetadata $metadata, bool $hasProbability): string
    {
        $context = $metadata->filteredContext ?? [];
        // A decision that was resolved by the server may not say which fields count.
        $fields = $metadata->outcomeContextFields ?? ($hasProbability ? array_keys($context) : []);
        sort($fields, SORT_STRING);

        $parts = [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $context)) {
                $parts[] = self::describeValue((string) $field) . ':' . self::describeValue($context[$field]);
            }
        }

        return implode(',', $parts);
    }

    /**
     * Text that differs for different values. Never throws: the context can
     * hold anything.
     */
    private static function describeValue(mixed $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR);
        } catch (\Throwable) { // A JsonSerializable can throw anything.
            return is_scalar($value) ? Strings::jsString($value) : get_debug_type($value);
        }
    }

    private static function scalarToString(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if ($value === null) {
            return 'null';
        }
        if (is_float($value) && !is_finite($value)) {
            return Strings::jsString($value); // Casting NAN to a string raises a warning.
        }
        if (is_scalar($value)) {
            return (string) $value;
        }

        return '';
    }

    private static function nowMs(): float
    {
        return microtime(true) * 1000;
    }
}
