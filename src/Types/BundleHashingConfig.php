<?php

declare(strict_types=1);

namespace Traffical\Types;

use Traffical\Support\Json;

/**
 * Hashing configuration in the bundle.
 */
final class BundleHashingConfig
{
    public function __construct(
        /** The context field name to use as the unit key. */
        public readonly string $unitKey,
        /** Total number of buckets for allocation. */
        public readonly int $bucketCount,
    ) {
    }

    /**
     * @param array{unitKey?: mixed, bucketCount?: mixed} $data
     *
     * @throws MalformedBundleException when the hashing config is unusable (S8,
     *     S11): a missing/empty unitKey, or a bucketCount that is not an integer
     *     in [1, 2^31 - 1]. Bucketing would be non-deterministic or overflow.
     */
    public static function fromArray(array $data): self
    {
        $unitKey = $data['unitKey'] ?? null;
        if (!is_string($unitKey)) {
            throw new MalformedBundleException('hashing.unitKey is missing or not a string');
        }

        $bucketCount = Json::exactInt($data['bucketCount'] ?? null);
        if ($bucketCount === null) {
            throw new MalformedBundleException('hashing.bucketCount is missing or not an integer');
        }

        $hashing = new self(
            unitKey: $unitKey,
            bucketCount: $bucketCount,
        );
        BundleValidator::validateHashing($hashing);

        return $hashing;
    }

    /**
     * @return array{unitKey: string, bucketCount: int}
     */
    public function toArray(): array
    {
        return ['unitKey' => $this->unitKey, 'bucketCount' => $this->bucketCount];
    }
}
