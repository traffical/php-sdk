<?php

declare(strict_types=1);

namespace Traffical\Tests\Unit\Engine;

use PHPUnit\Framework\TestCase;
use Traffical\Engine\ResolutionEngine;
use Traffical\Types\ConfigBundle;

/**
 * `filteredContext` (contextLogging.allowedFields) uses the same field lookup
 * as condition evaluation: literal flat key first, then dot-path traversal.
 */
final class FilteredContextTest extends TestCase
{
    public function testDottedAllowedFieldResolvesFlatFirstThenNested(): void
    {
        $bundle = self::bundle(['user.device_type']);
        $defaults = ['ui.color' => '#FFFFFF'];

        // Nested context: the dotted entry captures context.user.device_type.
        $nested = ResolutionEngine::decide(
            $bundle,
            ['userId' => 'u', 'user' => ['device_type' => 'tablet']],
            $defaults,
        );
        self::assertSame(['user.device_type' => 'tablet'], $nested->metadata->filteredContext);

        // Flat context: the literal key wins over the nested object.
        $both = ResolutionEngine::decide(
            $bundle,
            ['userId' => 'u', 'user.device_type' => 'phone', 'user' => ['device_type' => 'tablet']],
            $defaults,
        );
        self::assertSame(['user.device_type' => 'phone'], $both->metadata->filteredContext);

        // Neither shape: nothing is captured.
        $none = ResolutionEngine::decide($bundle, ['userId' => 'u'], $defaults);
        self::assertNull($none->metadata->filteredContext);
    }

    public function testUndottedAllowedFieldsUnchanged(): void
    {
        $bundle = self::bundle(['plan', 'country']);
        $decision = ResolutionEngine::decide(
            $bundle,
            ['userId' => 'u', 'plan' => 'pro', 'secret' => 'hidden'],
            ['ui.color' => '#FFFFFF'],
        );
        self::assertSame(['plan' => 'pro'], $decision->metadata->filteredContext);
    }

    /**
     * @param list<string> $allowedFields
     */
    private static function bundle(array $allowedFields): ConfigBundle
    {
        return ConfigBundle::fromArray([
            'version' => 'v',
            'orgId' => 'o',
            'projectId' => 'p',
            'env' => 'production',
            'hashing' => ['unitKey' => 'userId', 'bucketCount' => 1000],
            'parameters' => [
                [
                    'key' => 'ui.color',
                    'type' => 'string',
                    'default' => '#000000',
                    'layerId' => 'layer_ui',
                    'namespace' => 'ui',
                ],
            ],
            'layers' => [
                [
                    'id' => 'layer_ui',
                    'policies' => [
                        [
                            'id' => 'policy_ui',
                            'state' => 'running',
                            'kind' => 'static',
                            'contextLogging' => ['allowedFields' => $allowedFields],
                            'allocations' => [
                                [
                                    'name' => 'blue',
                                    'bucketRange' => [0, 999],
                                    'overrides' => ['ui.color' => '#0000FF'],
                                ],
                            ],
                            'conditions' => [],
                        ],
                    ],
                ],
            ],
        ]);
    }
}
