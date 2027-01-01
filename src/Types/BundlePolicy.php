<?php

declare(strict_types=1);

namespace Traffical\Types;

use Traffical\Support\Json;

/**
 * Policy definition in the bundle.
 */
final class BundlePolicy
{
    /**
     * @param list<BundleAllocation> $allocations
     * @param list<BundleCondition> $conditions
     * @param array{start: int, end: int}|null $eligibleBucketRange
     */
    public function __construct(
        public readonly string $id,
        /** "draft" | "running" | "paused" | "completed". */
        public readonly string $state,
        /** "static" | "adaptive". */
        public readonly string $kind,
        public readonly array $allocations,
        public readonly array $conditions,
        public readonly ?string $stateVersion = null,
        public readonly ?BundleContextLogging $contextLogging = null,
        public readonly ?BundleContextualModel $contextualModel = null,
        public readonly ?EntityConfig $entityConfig = null,
        public readonly ?array $eligibleBucketRange = null,
        /** Stable key of the policy (for warehouse data matching). */
        public readonly ?string $key = null,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws MalformedBundleException when a field has the wrong type
     */
    public static function fromArray(array $data): self
    {
        return new self(
            id: Json::str($data, 'id'),
            // Only "running" is active, so an unknown state is inactive (S11).
            state: Json::str($data, 'state', 'draft'),
            kind: Json::str($data, 'kind', 'static'),
            allocations: array_map(
                BundleAllocation::fromArray(...),
                BundleValidator::objects($data['allocations'] ?? null, 'policies[].allocations'),
            ),
            conditions: array_map(
                BundleCondition::fromArray(...),
                BundleValidator::objects($data['conditions'] ?? [], 'policies[].conditions'),
            ),
            stateVersion: Json::strOrNull($data, 'stateVersion'),
            contextLogging: isset($data['contextLogging']) && is_array($data['contextLogging'])
                ? BundleContextLogging::fromArray($data['contextLogging'])
                : null,
            contextualModel: isset($data['contextualModel']) && is_array($data['contextualModel'])
                ? BundleContextualModel::tryFromArray($data['contextualModel'])
                : null,
            entityConfig: isset($data['entityConfig']) && is_array($data['entityConfig'])
                ? EntityConfig::fromArray($data['entityConfig'])
                : null,
            eligibleBucketRange: self::eligibleBucketRange($data['eligibleBucketRange'] ?? null),
            key: Json::strOrNull($data, 'key'),
        );
    }

    /**
     * Bundles carry `{start, end}`. The schema describes `[start, end]`. A range
     * without two integers is absent.
     *
     * @return array{start: int, end: int}|null
     */
    private static function eligibleBucketRange(mixed $range): ?array
    {
        if (!is_array($range)) {
            return null;
        }
        $start = Json::exactInt($range['start'] ?? $range[0] ?? null);
        $end = Json::exactInt($range['end'] ?? $range[1] ?? null);

        return $start !== null && $end !== null ? ['start' => $start, 'end' => $end] : null;
    }
}
