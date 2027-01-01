<?php

declare(strict_types=1);

namespace Traffical\Types;

use Traffical\Support\Json;

/**
 * Parameter definition in the bundle.
 */
final class BundleParameter
{
    public function __construct(
        /** Parameter key (e.g. "ui.primaryColor"). */
        public readonly string $key,
        /** Value type: "string" | "number" | "boolean" | "json". */
        public readonly string $type,
        /** Default value when no policy overrides apply. */
        public readonly mixed $default,
        /** The layer this parameter belongs to. */
        public readonly string $layerId,
        /** Namespace for organizational purposes. */
        public readonly string $namespace,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws MalformedBundleException when there is no default
     */
    public static function fromArray(array $data): self
    {
        if (!array_key_exists('default', $data)) {
            throw new MalformedBundleException('parameters[].default is missing');
        }

        return new self(
            key: Json::str($data, 'key'),
            type: Json::str($data, 'type'),
            default: $data['default'],
            layerId: Json::str($data, 'layerId'),
            namespace: Json::str($data, 'namespace'),
        );
    }

    /**
     * @return array{key: string, type: string, default: mixed, layerId: string, namespace: string}
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'type' => $this->type,
            'default' => $this->default,
            'layerId' => $this->layerId,
            'namespace' => $this->namespace,
        ];
    }
}
