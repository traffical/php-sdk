<?php

declare(strict_types=1);

namespace Traffical\Engine;

use Traffical\Types\BundleCondition;

/**
 * Condition evaluation. Conditions are AND-ed: all must match for a policy to
 * apply. Mirrors core-ts semantics including JS strict-equality behavior and
 * the spec's two-step field lookup: literal flat key first ("url.pathname" as
 * one key, dots included), then dot-path nested access.
 */
final class Conditions
{
    /**
     * Evaluates all conditions against a context (AND logic). Empty = match.
     *
     * @param list<BundleCondition> $conditions
     * @param array<string, mixed> $context
     */
    public static function evaluateAll(array $conditions, array $context): bool
    {
        foreach ($conditions as $condition) {
            if (!self::evaluate($condition, $context)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Evaluates a single condition against a context.
     *
     * @param array<string, mixed> $context
     */
    public static function evaluate(BundleCondition $condition, array $context): bool
    {
        $contextValue = self::getNestedValue($context, $condition->field);
        $value = $condition->value;
        $values = $condition->values;

        switch ($condition->op) {
            case 'eq':
                return self::jsStrictEquals($contextValue, $value);

            case 'neq':
                return !self::jsStrictEquals($contextValue, $value);

            case 'in':
                if (!is_array($values)) {
                    return false;
                }

                return self::includes($values, $contextValue);

            case 'nin':
                if (!is_array($values)) {
                    return true;
                }

                return !self::includes($values, $contextValue);

                // Relational ops (S3 strict typing / S5 omitted value): match ONLY
                // when the context value is a number AND the condition threshold is
                // a number. A numeric STRING threshold ("100") does not coerce, and
                // an omitted threshold (null) never matches.
            case 'gt':
                return self::isNumber($contextValue) && self::isNumber($value)
                    && (float) $contextValue > (float) $value;

            case 'gte':
                return self::isNumber($contextValue) && self::isNumber($value)
                    && (float) $contextValue >= (float) $value;

            case 'lt':
                return self::isNumber($contextValue) && self::isNumber($value)
                    && (float) $contextValue < (float) $value;

            case 'lte':
                return self::isNumber($contextValue) && self::isNumber($value)
                    && (float) $contextValue <= (float) $value;

            case 'contains':
                return is_string($contextValue) && is_string($value)
                    && str_contains($contextValue, $value);

            case 'startsWith':
                return is_string($contextValue) && is_string($value)
                    && str_starts_with($contextValue, $value);

            case 'endsWith':
                return is_string($contextValue) && is_string($value)
                    && str_ends_with($contextValue, $value);

            case 'regex':
                if (!is_string($contextValue) || !is_string($value)) {
                    return false;
                }
                $delimiter = "\x01";
                $result = @preg_match($delimiter . $value . $delimiter, $contextValue);

                return $result === 1;

            case 'exists':
                return !($contextValue instanceof Undefined) && $contextValue !== null;

            case 'notExists':
                return $contextValue instanceof Undefined || $contextValue === null;

            default:
                return false;
        }
    }

    /**
     * Resolves a condition field against the context (spec "Field lookup").
     *
     * 1. Flat key: if `$context` has a key equal to the full `$path` (dots
     *    included) its value is returned as-is — an explicit `null` is still
     *    a hit (JS `null`, treated as absent by the operators) and no
     *    traversal runs.
     * 2. Nested: otherwise `$path` is split on `.` and walked. Returns the
     *    {@see Undefined} sentinel when any segment is missing (JS
     *    `undefined`).
     *
     * Precedence: `['a.b' => 1, 'a' => ['b' => 2]]` resolves `a.b` to `1`.
     * Never throws on a missing path.
     *
     * @param array<string, mixed> $context
     */
    public static function getNestedValue(array $context, string $path): mixed
    {
        if (array_key_exists($path, $context)) {
            return $context[$path];
        }

        $parts = explode('.', $path);
        $current = $context;

        foreach ($parts as $part) {
            if ($current instanceof Undefined || $current === null) {
                return Undefined::instance();
            }

            if (is_array($current)) {
                if (array_key_exists($part, $current)) {
                    $current = $current[$part];
                } elseif ($part === 'length' && array_is_list($current)) {
                    // JS arrays expose `.length`; mirror it for the `tags.length`
                    // style predicates the reference engine supports.
                    $current = count($current);
                } else {
                    return Undefined::instance();
                }
            } else {
                return Undefined::instance();
            }
        }

        return $current;
    }

    /**
     * Replicates JavaScript `===` for the value types present in bundles:
     * numbers compare by value (JS numbers are all doubles), strings/bools/null
     * by identity, and objects/arrays are never equal (reference semantics).
     */
    private static function jsStrictEquals(mixed $a, mixed $b): bool
    {
        if ($a instanceof Undefined || $b instanceof Undefined) {
            return false;
        }
        if (self::isNumber($a) && self::isNumber($b)) {
            return (float) $a === (float) $b;
        }
        if (self::isNumber($a) || self::isNumber($b)) {
            return false;
        }
        if (is_array($a) || is_array($b)) {
            // JS object/array equality is by reference; bundle-decoded arrays are
            // distinct objects, so they never compare equal.
            return false;
        }

        return $a === $b;
    }

    /**
     * Array.includes() with JS strict-equality semantics.
     *
     * @param list<mixed> $haystack
     */
    private static function includes(array $haystack, mixed $needle): bool
    {
        foreach ($haystack as $candidate) {
            if (self::jsStrictEquals($needle, $candidate)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @phpstan-assert-if-true int|float $value
     */
    private static function isNumber(mixed $value): bool
    {
        return is_int($value) || is_float($value);
    }
}
