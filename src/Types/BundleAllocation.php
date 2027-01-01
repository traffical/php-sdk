<?php

declare(strict_types=1);

namespace Traffical\Types;

use Traffical\Support\Json;

/**
 * Allocation in the bundle: a bucket range mapped to parameter overrides.
 */
final class BundleAllocation
{
    /**
     * @param array{0: int, 1: int} $bucketRange Inclusive [start, end] range.
     * @param array<string, mixed> $overrides Parameter overrides for this allocation.
     */
    public function __construct(
        /** Unique allocation ID. Null when the bundle omits it. */
        public readonly ?string $id,
        public readonly string $name,
        public readonly array $bucketRange,
        public readonly array $overrides,
        /** Stable key of the allocation (for warehouse data matching). */
        public readonly ?string $key = null,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws MalformedBundleException when the bucket range or the overrides
     *     have the wrong type
     */
    public static function fromArray(array $data): self
    {
        $range = Json::arr($data, 'bucketRange');
        $start = Json::exactInt($range[0] ?? null);
        $end = Json::exactInt($range[1] ?? null);
        if ($start === null || $end === null || count($range) !== 2) {
            // Never guess a bound: that moves units to another allocation.
            throw new MalformedBundleException('allocations[].bucketRange is not a pair of integers');
        }

        $overrides = $data['overrides'] ?? [];
        // PHP decodes an empty JSON object to an empty list.
        if (!is_array($overrides) || ($overrides !== [] && array_is_list($overrides))) {
            throw new MalformedBundleException('allocations[].overrides is not an object');
        }

        /** @var array<string, mixed> $overrides */
        return new self(
            id: Json::strOrNull($data, 'id'),
            name: Json::str($data, 'name'),
            bucketRange: [$start, $end],
            overrides: $overrides,
            key: Json::strOrNull($data, 'key'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $out = [
            'id' => $this->id,
            'name' => $this->name,
            'bucketRange' => $this->bucketRange,
            'overrides' => (object) $this->overrides,
        ];
        if ($this->key !== null) {
            $out['key'] = $this->key;
        }

        return $out;
    }
}
