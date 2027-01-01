<?php

declare(strict_types=1);

namespace Traffical\Types;

use Traffical\Support\Json;

/**
 * Context logging configuration: which context fields to include in exposure
 * events for contextual bandit training.
 */
final class BundleContextLogging
{
    /**
     * @param list<string> $allowedFields
     */
    public function __construct(
        public readonly array $allowedFields,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(allowedFields: array_values(array_filter(Json::arr($data, 'allowedFields'), is_string(...))));
    }
}
