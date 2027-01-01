<?php

declare(strict_types=1);

namespace Traffical\Support;

/**
 * How often the server suggests to refresh the config (S11).
 *
 * @internal
 */
final class RefreshHint
{
    private const MIN_MS = 1_000;
    private const MAX_MS = 86_400_000;

    /**
     * Parses a hint from a header or body, clamped to 1 second to 24 hours.
     * Returns null for anything that is not a positive, finite number: a hint
     * of 0 must not lead to a refresh without delay.
     */
    public static function parse(mixed $value): ?int
    {
        $ms = Json::number($value);
        if ($ms === null || $ms <= 0) {
            return null;
        }

        return (int) min(max($ms, self::MIN_MS), self::MAX_MS);
    }
}
