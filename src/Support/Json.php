<?php

declare(strict_types=1);

namespace Traffical\Support;

use Psr\Log\LoggerInterface;

/**
 * Typed accessors for decoded-JSON arrays. Centralizes the mixed -> scalar
 * narrowing at the deserialization boundary so DTO factories stay free of
 * unchecked casts.
 *
 * Numbers follow S11: one that is not finite (`1e400`, `"NaN"`) is absent, and
 * so is one that does not fit an integer field. It is never truncated into a
 * different, plausible number.
 */
final class Json
{
    /** Largest integer that every SDK represents exactly (2^53 - 1). */
    public const MAX_SAFE_INTEGER = 9_007_199_254_740_991;

    /** json_encode() allows 512 levels. */
    private const MAX_DEPTH = 500;

    /** Most arrays and objects that are repaired in one payload. */
    private const MAX_REPAIRED_CONTAINERS = 10_000;

    /**
     * Encodes a value as JSON. Never throws, whatever the application put in
     * (S11). Numbers that are not finite become `null`, as JavaScript's
     * `JSON.stringify` writes them, and so does anything else that has no JSON
     * form. The rest of the payload is kept.
     */
    public static function encode(mixed $value, ?LoggerInterface $logger = null): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) { // A JsonSerializable can throw anything.
            $logger?->warning('[Traffical] Replaced values that cannot be encoded as JSON', [
                'error' => $e->getMessage(),
            ]);
        }

        $containers = self::MAX_REPAIRED_CONTAINERS;

        return json_encode(
            self::repair($value, 0, $containers, []),
            JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE,
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function str(array $data, string $key, string $default = ''): string
    {
        return self::scalarString($data[$key] ?? null) ?? $default;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function strOrNull(array $data, string $key): ?string
    {
        return self::scalarString($data[$key] ?? null);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function int(array $data, string $key, int $default = 0): int
    {
        return self::intOrNull($data, $key) ?? $default;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function intOrNull(array $data, string $key): ?int
    {
        return self::exactInt(self::number($data[$key] ?? null));
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function float(array $data, string $key, float $default = 0.0): float
    {
        return self::floatOrNull($data, $key) ?? $default;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function floatOrNull(array $data, string $key): ?float
    {
        $number = self::number($data[$key] ?? null);

        return $number === null ? null : (float) $number;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function bool(array $data, string $key, bool $default = false): bool
    {
        $value = $data[$key] ?? null;

        return is_bool($value) ? $value : $default;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<int|string, mixed>
     */
    public static function arr(array $data, string $key): array
    {
        $value = $data[$key] ?? null;

        return is_array($value) ? $value : [];
    }

    /**
     * Represents a JSON *map* field for serialization: an empty PHP array
     * encodes as a JSON array (`[]`), but the events schema types these fields
     * as objects, so an empty map must serialize as `{}`. Returns a stdClass for
     * empty maps and the array unchanged otherwise.
     *
     * @param array<string, mixed> $map
     * @return \stdClass|array<string, mixed>
     */
    public static function map(array $map): \stdClass|array
    {
        return $map === [] ? new \stdClass() : $map;
    }

    /**
     * The value as a finite number, or null. Accepts a numeric string.
     */
    public static function number(mixed $value): int|float|null
    {
        if (is_string($value) && is_numeric($value)) {
            $value += 0;
        }

        return is_int($value) || (is_float($value) && is_finite($value)) ? $value : null;
    }

    /**
     * The value as an int, or null if it is not a whole number or does not fit.
     */
    public static function exactInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (!is_float($value) || floor($value) !== $value || abs($value) > self::MAX_SAFE_INTEGER) {
            return null;
        }

        return (int) $value;
    }

    private static function scalarString(mixed $value): ?string
    {
        if (is_float($value) && !is_finite($value)) {
            return null;
        }

        return is_scalar($value) ? (string) $value : null;
    }

    /**
     * Returns the value with everything replaced that json_encode() refuses.
     *
     * @param int $containers How many more arrays and objects may be visited.
     * @param array<array-key, true> $parents What contains this value, to stop at a cycle.
     */
    private static function repair(mixed $value, int $depth, int &$containers, array $parents): mixed
    {
        if (is_float($value)) {
            return is_finite($value) ? $value : null;
        }
        if ($value === null || is_scalar($value)) {
            return $value;
        }
        if ($depth >= self::MAX_DEPTH || --$containers < 0) {
            return null;
        }
        if (is_object($value)) {
            return self::repairObject($value, $depth, $containers, $parents);
        }
        if (!is_array($value)) {
            return null; // A resource.
        }

        $repaired = [];
        foreach ($value as $key => $item) {
            // An array can only contain itself through a reference.
            $reference = \ReflectionReference::fromArrayElement($value, $key)?->getId();
            if ($reference !== null && isset($parents[$reference])) {
                $repaired[$key] = null;
                continue;
            }
            $repaired[$key] = self::repair(
                $item,
                $depth + 1,
                $containers,
                $reference === null ? $parents : $parents + [$reference => true],
            );
        }

        return $repaired;
    }

    /**
     * @param array<array-key, true> $parents
     */
    private static function repairObject(object $object, int $depth, int &$containers, array $parents): mixed
    {
        $id = spl_object_id($object);
        if (isset($parents[$id])) {
            return null;
        }
        $parents[$id] = true;

        try {
            // Dates, enums and most other objects are fine as they are, unless
            // they are too deep together with what contains them.
            $json = json_encode($object, JSON_THROW_ON_ERROR, max(1, self::MAX_DEPTH - $depth));

            return json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            // Repair its parts instead.
        }

        try {
            $data = $object instanceof \JsonSerializable ? $object->jsonSerialize() : $object;
        } catch (\Throwable) {
            return null;
        }

        return $data === $object
            ? (object) self::repair(get_object_vars($object), $depth, $containers, $parents)
            : self::repair($data, $depth + 1, $containers, $parents);
    }
}
