<?php

declare(strict_types=1);

namespace Traffical\Types;

use Traffical\Support\Json;

/**
 * Layer definition in the bundle.
 */
final class BundleLayer
{
    /**
     * @param list<BundlePolicy> $policies
     */
    public function __construct(
        public readonly string $id,
        public readonly array $policies,
        /**
         * Unit key override for this layer. When set, the SDK reads this
         * context field instead of bundle.hashing.unitKey for bucketing.
         * Null when no (valid) override is configured.
         */
        public readonly ?string $unitKey = null,
        /**
         * True when an override key WAS supplied but is empty or whitespace-only
         * (S1). Such an override is invalid: the layer is skipped (bucket -1)
         * and MUST NOT fall back to the project unit key. Kept distinct from a
         * plain absent override so resolution can tell the two apart.
         */
        public readonly bool $invalidUnitKeyOverride = false,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws MalformedBundleException when a field has the wrong type
     */
    public static function fromArray(array $data): self
    {
        // S1: reject an empty/whitespace-only override at parse (degrade, don't
        // throw). We null the override AND flag it invalid so the layer is
        // skipped rather than silently falling back to the project unit key.
        $rawOverride = $data['unitKey'] ?? null;
        if ($rawOverride !== null && !is_string($rawOverride)) {
            throw new MalformedBundleException('layers[].unitKey is not a string');
        }
        $invalidOverride = $rawOverride !== null && trim($rawOverride) === '';
        $unitKey = $invalidOverride ? null : $rawOverride;

        return new self(
            id: Json::str($data, 'id'),
            policies: array_map(
                BundlePolicy::fromArray(...),
                BundleValidator::objects($data['policies'] ?? null, 'layers[].policies'),
            ),
            unitKey: $unitKey,
            invalidUnitKeyOverride: $invalidOverride,
        );
    }
}
