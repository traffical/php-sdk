<?php

declare(strict_types=1);

namespace Traffical\Types;

use Traffical\Support\Json;

/**
 * Decides whether a config bundle is safe to resolve (S8, S11).
 *
 * The answer is yes or no. A bundle that is used in part puts units in the
 * wrong allocation, which is worse than keeping the last good one.
 *
 * It runs on every bundle, however it got here: fetched, read from a file or
 * cache, or built by the application. Parsing catches values of the wrong type
 * before they are converted, this class checks what came out.
 *
 * Not checked: values that may be anything (parameter defaults, overrides,
 * condition values) and fields the resolver can do without.
 *
 * @internal
 */
final class BundleValidator
{
    /** Bucket arithmetic can't overflow below this (S11). */
    private const MAX_BUCKET_COUNT = 2_147_483_647;

    /** @var array<class-string, int> */
    private static array $propertyCounts = [];

    /**
     * @throws MalformedBundleException
     */
    public static function validate(ConfigBundle $bundle): void
    {
        self::requireComplete($bundle, 'bundle');
        self::validateHashing($bundle->hashing);

        foreach (self::listOf(BundleParameter::class, $bundle->parameters, 'parameters') as $parameter) {
            self::requireText($parameter->key, 'parameters[].key');
            self::requireText($parameter->layerId, 'parameters[].layerId');
        }

        foreach (self::listOf(BundleLayer::class, $bundle->layers, 'layers') as $layer) {
            self::requireText($layer->id, 'layers[].id');
            foreach (self::listOf(BundlePolicy::class, $layer->policies, 'layers[].policies') as $policy) {
                self::validatePolicy($policy);
            }
        }

        foreach ($bundle->entityState ?? [] as $state) {
            self::requireComplete($state, 'entityState');
        }
    }

    /**
     * @throws MalformedBundleException
     */
    public static function validateHashing(BundleHashingConfig $hashing): void
    {
        self::requireComplete($hashing, 'hashing');
        self::requireText(trim($hashing->unitKey), 'hashing.unitKey');
        if ($hashing->bucketCount < 1 || $hashing->bucketCount > self::MAX_BUCKET_COUNT) {
            throw new MalformedBundleException('hashing.bucketCount is not in [1, 2^31 - 1]');
        }
    }

    /**
     * Returns a decoded JSON array of objects.
     *
     * @return list<array<string, mixed>>
     *
     * @throws MalformedBundleException when it is anything else
     */
    public static function objects(mixed $value, string $path): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new MalformedBundleException("{$path} is missing or not an array");
        }
        foreach ($value as $item) {
            if (!is_array($item)) {
                throw new MalformedBundleException("{$path} has an entry that is not an object");
            }
        }

        /** @var list<array<string, mixed>> $value */
        return $value;
    }

    private static function validatePolicy(BundlePolicy $policy): void
    {
        self::requireText($policy->id, 'policies[].id');

        foreach (self::listOf(BundleCondition::class, $policy->conditions, 'policies[].conditions') as $condition) {
            self::requireText($condition->field, 'conditions[].field');
            self::requireText($condition->op, 'conditions[].op');
        }

        foreach (self::listOf(BundleAllocation::class, $policy->allocations, 'policies[].allocations') as $allocation) {
            self::requireText($allocation->name, 'allocations[].name');
            self::validateBucketRange($allocation->bucketRange);
        }

        foreach ([$policy->contextLogging, $policy->contextualModel, $policy->entityConfig] as $part) {
            if ($part !== null) {
                self::requireComplete($part, 'policies[]');
            }
        }
    }

    /**
     * @param array<mixed> $range
     */
    private static function validateBucketRange(array $range): void
    {
        $start = $range[0] ?? null;
        $end = $range[1] ?? null;
        if (!is_int($start) || !is_int($end)) {
            throw new MalformedBundleException('allocations[].bucketRange is not a pair of integers');
        }

        // S11 asks for start <= end. But a policy whose rollout is set to 0% is
        // served with [start, start - 1], an empty range. It matches no bucket,
        // so it is safe. Rejecting the bundle would undo that change, and drop
        // all other policies as well.
        if ($start < 0 || $end < $start - 1 || $end > Json::MAX_SAFE_INTEGER) {
            throw new MalformedBundleException('allocations[].bucketRange is negative, inverted or too large');
        }
    }

    private static function requireText(string $value, string $path): void
    {
        if ($value === '') {
            throw new MalformedBundleException("{$path} is missing or empty");
        }
    }

    /**
     * Returns the value if it is a list of complete objects of this class. An
     * application that builds the bundle itself can pass any array.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     * @param array<mixed> $value
     * @return list<T>
     */
    private static function listOf(string $class, array $value, string $path): array
    {
        if (!array_is_list($value)) {
            throw new MalformedBundleException("{$path} is not a list");
        }
        foreach ($value as $item) {
            if (!$item instanceof $class) {
                throw new MalformedBundleException("{$path} has an entry that is not a {$class}");
            }
            self::requireComplete($item, $path);
        }

        /** @var list<T> $value */
        return $value;
    }

    /**
     * Rejects an object without all of its properties. A cache shared with
     * another version of the SDK can return one: unserialize() skips the
     * constructor, and reading a property it did not set throws.
     */
    private static function requireComplete(object $object, string $path): void
    {
        self::$propertyCounts[$object::class] ??= count((new \ReflectionClass($object))->getProperties());
        if (count(get_object_vars($object)) !== self::$propertyCounts[$object::class]) {
            throw new MalformedBundleException("{$path} was written by another version of the SDK");
        }
    }
}
