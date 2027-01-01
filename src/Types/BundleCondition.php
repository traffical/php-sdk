<?php

declare(strict_types=1);

namespace Traffical\Types;

use Traffical\Support\Json;

/**
 * Condition in the bundle. Context predicate evaluated for policy eligibility.
 */
final class BundleCondition
{
    public function __construct(
        /** Context field to evaluate (dot notation supported). */
        public readonly string $field,
        /**
         * Comparison operator: eq | neq | in | nin | gt | gte | lt | lte |
         * contains | startsWith | endsWith | regex | exists | notExists.
         */
        public readonly string $op,
        /** Single value for binary operators. */
        public readonly mixed $value = null,
        /**
         * Multiple values for "in"/"nin" operators.
         *
         * @var list<mixed>|null
         */
        public readonly ?array $values = null,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $value = $data['value'] ?? null;
        $values = $data['values'] ?? null;

        return new self(
            field: Json::str($data, 'field'),
            op: Json::str($data, 'op'),
            // S11: a number that is not finite is absent. Nothing matches it (S5).
            value: is_float($value) && !is_finite($value) ? null : $value,
            values: is_array($values) ? array_values($values) : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $out = ['field' => $this->field, 'op' => $this->op];
        if ($this->value !== null) {
            $out['value'] = $this->value;
        }
        if ($this->values !== null) {
            $out['values'] = $this->values;
        }

        return $out;
    }
}
