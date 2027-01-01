<?php

declare(strict_types=1);

namespace Traffical\Types;

use JsonException;
use Traffical\Support\Json;

/**
 * ConfigBundle — the complete configuration for a project/environment.
 * This is what the SDK fetches and caches.
 */
final class ConfigBundle
{
    /**
     * @param list<BundleParameter> $parameters
     * @param list<BundleLayer> $layers
     * @param array<string, BundleEntityPolicyState>|null $entityState
     */
    public function __construct(
        /** ISO timestamp for cache invalidation / ETag generation. */
        public readonly string $version,
        public readonly string $orgId,
        public readonly string $projectId,
        public readonly string $env,
        public readonly BundleHashingConfig $hashing,
        public readonly array $parameters,
        public readonly array $layers,
        public readonly ?array $entityState = null,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws MalformedBundleException when the bundle is malformed (S8, S11),
     *     see {@see BundleValidator}. It is rejected as a whole. Callers catch
     *     this and fail open to a good bundle/defaults.
     */
    public static function fromArray(array $data): self
    {
        $hashing = $data['hashing'] ?? null;
        if (!is_array($hashing)) {
            throw new MalformedBundleException('bundle is missing the hashing config');
        }

        $entityState = null;
        if (isset($data['entityState']) && is_array($data['entityState'])) {
            $entityState = [];
            foreach ($data['entityState'] as $policyId => $state) {
                if (is_array($state)) {
                    $entityState[(string) $policyId] = BundleEntityPolicyState::fromArray($state);
                }
            }
        }

        $bundle = new self(
            version: Json::str($data, 'version'),
            orgId: Json::str($data, 'orgId'),
            projectId: Json::str($data, 'projectId'),
            env: Json::str($data, 'env'),
            hashing: BundleHashingConfig::fromArray($hashing),
            parameters: array_map(
                BundleParameter::fromArray(...),
                BundleValidator::objects($data['parameters'] ?? null, 'parameters'),
            ),
            layers: array_map(
                BundleLayer::fromArray(...),
                BundleValidator::objects($data['layers'] ?? null, 'layers'),
            ),
            entityState: $entityState,
        );
        BundleValidator::validate($bundle);

        return $bundle;
    }

    /**
     * @throws JsonException when the payload is not valid JSON
     * @throws MalformedBundleException when the bundle is malformed (S8, S11)
     */
    public static function fromJson(string $json): self
    {
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new MalformedBundleException('bundle is not a JSON object');
        }

        return self::fromArray($data);
    }
}
