<?php

declare(strict_types=1);

namespace Traffical\Tests\Unit\Dedup;

use JsonSerializable;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Traffical\Dedup\DecisionDeduplicator;
use Traffical\Engine\EdgeResult;
use Traffical\Engine\ResolutionEngine;
use Traffical\Engine\ResolveOptions;
use Traffical\Types\ConfigBundle;
use Traffical\Types\DecisionMetadata;
use Traffical\Types\DecisionResult;

/**
 * What counts as the same decision.
 *
 * Decisions come from the real engine, so these tests also cover what it tells
 * the deduplicator.
 */
final class DecisionDeduplicatorTest extends TestCase
{
    public function testChangesWhenAnExperimentStartsOrEndsEvenIfTheValuesDoNot(): void
    {
        $before = self::hash(self::bundle(['id' => 'a', 'policies' => []]));
        $during = self::hash(self::bundle(['id' => 'a', 'policies' => [self::policy('p1')]]));
        $next = self::hash(self::bundle(['id' => 'a', 'policies' => [self::policy('p2')]]));
        self::assertCount(3, array_unique([$before, $during, $next]));

        $completed = self::policy('p1', ['state' => 'completed']);
        self::assertSame($before, self::hash(self::bundle(['id' => 'a', 'policies' => [$completed]])));
    }

    public function testChangesWhenTheUnitBecomesEligibleEvenIfTheValuesDoNot(): void
    {
        $conditions = [['field' => 'page', 'op' => 'eq', 'value' => 'checkout']];
        $config = self::bundle(['id' => 'a', 'policies' => [self::policy('p1', ['conditions' => $conditions])]]);
        self::assertNotSame(self::hash($config, ['page' => 'home']), self::hash($config, ['page' => 'checkout']));
    }

    public function testChangesWhenTheUnitMovesToAnotherAllocationWithTheSameValues(): void
    {
        $other = self::policy('p1', ['allocations' => [self::allocation('other')]]);
        self::assertNotSame(
            self::hash(self::bundle(['id' => 'a', 'policies' => [self::policy('p1')]])),
            self::hash(self::bundle(['id' => 'a', 'policies' => [$other]])),
        );
    }

    public function testIdentifiesAnAllocationWithoutAKeyByItsName(): void
    {
        $named = static fn (string $name): string => self::hash(self::bundle(['id' => 'a', 'policies' => [
            self::policy('p1', ['allocations' => [['name' => $name, 'bucketRange' => [0, 999], 'overrides' => []]]]),
        ]]));
        self::assertNotSame($named('Control'), $named('Treatment'));
    }

    public function testChangesWithTheValues(): void
    {
        $edited = self::policy('p1', ['allocations' => [['overrides' => ['a.value' => 1]] + self::allocation('control')]]);
        self::assertNotSame(
            self::hash(self::bundle(['id' => 'a', 'policies' => [self::policy('p1')]])),
            self::hash(self::bundle(['id' => 'a', 'policies' => [$edited]])),
        );
    }

    public function testChangesWithTheUnitOfALayerThatHasItsOwn(): void
    {
        $config = self::bundle(['id' => 'a', 'unitKey' => 'storeId', 'policies' => [self::policy('p1')]]);
        self::assertSame(self::hash($config, ['storeId' => 's1']), self::hash($config, ['storeId' => 's1']));
        self::assertNotSame(self::hash($config, ['storeId' => 's1']), self::hash($config, ['storeId' => 's2']));
    }

    public function testStaysTheSameForANewConfigVersionAndAnotherOrderOfTheLayers(): void
    {
        $a = ['id' => 'a', 'policies' => [self::policy('p1')]];
        $b = ['id' => 'b', 'policies' => [self::policy('p2')]];
        $hash = static fn (ConfigBundle $config): string => DecisionDeduplicator::hashDecision(
            self::decide($config, [], ['a.value' => 0, 'b.value' => 0]),
        );
        self::assertSame($hash(self::bundle($a, $b)), $hash(self::bundle($b, $a)));

        $decision = self::decide(self::bundle($a));
        self::assertSame(
            DecisionDeduplicator::hashDecision(self::withMetadata($decision, $decision->metadata->withConfigVersion('v1'))),
            DecisionDeduplicator::hashDecision(self::withMetadata($decision, $decision->metadata->withConfigVersion('v2'))),
        );
    }

    public function testIgnoresLayersThatWereNotRequested(): void
    {
        $a = ['id' => 'a', 'policies' => [self::policy('p1')]];
        $alone = self::hash(self::bundle($a));
        self::assertSame($alone, self::hash(self::bundle($a, ['id' => 'b', 'policies' => [self::policy('p2')]])));
        self::assertSame(
            $alone,
            self::hash(self::bundle($a, ['id' => 'b', 'policies' => [self::contextual()]]), ['country' => 'DE']),
        );
    }

    public function testIgnoresTheContextOfAPolicyWithoutProbabilities(): void
    {
        $policy = self::policy('p1', ['contextLogging' => ['allowedFields' => ['country']]]);
        $config = self::bundle(['id' => 'a', 'policies' => [$policy]]);
        self::assertSame(self::hash($config, ['country' => 'DE']), self::hash($config, ['country' => 'FR']));
    }

    public function testOfAContextualPolicyChangesWithTheLoggedContextAndTheProbability(): void
    {
        $config = self::bundle(['id' => 'a', 'policies' => [self::contextual()]]);
        $base = ['country' => 'DE', 'price' => 1];
        $otherCountry = ['country' => 'FR'] + $base;
        $otherPrice = ['price' => 2] + $base;

        // Always the same allocation.
        $allocations = array_map(
            static fn (array $context): ?string => self::decide($config, $context)->metadata->layers[0]->allocationKey,
            [$base, $otherCountry, $otherPrice],
        );
        self::assertCount(1, array_unique($allocations));

        self::assertSame(self::hash($config, $base), self::hash($config, $base));
        self::assertNotSame(self::hash($config, $base), self::hash($config, $otherCountry));
        self::assertNotSame(self::hash($config, $base), self::hash($config, $otherPrice));
        // Neither logged nor used.
        self::assertSame(self::hash($config, $base), self::hash($config, $base + ['scrollY' => 300]));
    }

    public function testOfAContextualPolicyChangesWithTheModel(): void
    {
        $hash = static fn (string $generatedAt): string => self::hash(
            self::bundle(['id' => 'a', 'policies' => [self::contextual($generatedAt)]]),
        );
        self::assertNotSame($hash('m1'), $hash('m2'));
    }

    public function testOfAContextualPolicyIgnoresWhatPoliciesInOtherLayersLog(): void
    {
        $config = self::bundle(
            ['id' => 'a', 'policies' => [self::contextual()]],
            ['id' => 'b', 'policies' => [self::perProduct('bundle')]],
        );
        $first = ['country' => 'DE', 'productId' => 'p1'];
        self::assertSame($first, self::decide($config, $first)->metadata->filteredContext);
        self::assertSame(self::hash($config, $first), self::hash($config, ['productId' => 'p2'] + $first));
    }

    public function testOfAPerEntityPolicyChangesWithTheEntity(): void
    {
        $inBundle = self::bundle(['id' => 'a', 'policies' => [self::perProduct('bundle')]]);
        self::assertNotSame(self::hash($inBundle, ['productId' => 'p1']), self::hash($inBundle, ['productId' => 'p2']));

        // Resolved by the edge, so without a probability: only the entity counts.
        $byEdge = self::bundle(['id' => 'a', 'policies' => [self::perProduct('edge')]]);
        $edge = static fn (string $entityId, int $position): string => self::hash(
            $byEdge,
            ['productId' => $entityId, 'position' => $position],
            new ResolveOptions(['pol_entity' => new EdgeResult(0, $entityId)]),
        );
        self::assertNotSame($edge('p1', 1), $edge('p2', 1));
        self::assertSame($edge('p1', 1), $edge('p1', 2));
    }

    public function testUsesAllOfTheLoggedContextIfTheDecisionDoesNotSayWhichFieldsCount(): void
    {
        $config = self::bundle(['id' => 'a', 'policies' => [self::contextual()]]);
        $fromServer = static function (string $country) use ($config): string {
            $decision = self::decide($config, ['country' => $country]);
            $metadata = $decision->metadata->toArray();
            unset($metadata['outcomeContextFields']);

            return DecisionDeduplicator::hashDecision(self::withMetadata($decision, DecisionMetadata::fromArray($metadata)));
        };
        self::assertSame($fromServer('DE'), $fromServer('DE'));
        self::assertNotSame($fromServer('DE'), $fromServer('FR'));
    }

    public function testMetadataKeepsTheFieldsThatCount(): void
    {
        $config = self::bundle(['id' => 'a', 'policies' => [self::contextual()]]);
        $metadata = self::decide($config, ['country' => 'DE'])->metadata;
        self::assertSame(['country'], $metadata->outcomeContextFields);
        self::assertSame(['country'], $metadata->withConfigVersion('v2')->outcomeContextFields);
        self::assertSame(['country'], DecisionMetadata::fromArray($metadata->toArray())->outcomeContextFields);

        $static = self::bundle(['id' => 'a', 'policies' => [self::policy('p1')]]);
        self::assertNull(self::decide($static)->metadata->outcomeContextFields);
        self::assertArrayNotHasKey('outcomeContextFields', self::decide($static)->metadata->toArray());
    }

    public function testAcceptsAContextThatCannotBeSerialized(): void
    {
        $config = self::bundle(['id' => 'a', 'policies' => [self::contextual()]]);
        $recursive = [];
        $recursive['self'] = &$recursive;
        $throwing = new class () implements JsonSerializable {
            public function jsonSerialize(): mixed
            {
                throw new RuntimeException('not now');
            }
        };
        $values = [
            'recursive' => $recursive,
            'throwing' => $throwing,
            'resource' => STDERR,
            'closure' => static fn (): int => 1,
            'nan' => NAN,
            'infinite' => INF,
            'not utf-8' => "Z\xFCrich",
            'also not utf-8' => "Z\xF6rich",
            'null' => null,
            'string' => '1',
            'integer' => 1,
        ];

        $hashes = array_map(static fn (mixed $value): string => self::hash($config, ['country' => $value]), $values);
        self::assertSame(array_keys($values), array_keys(array_unique($hashes)));
    }

    public function testLetsADecisionThroughOncePerUnitAndTtl(): void
    {
        $hash = self::hash(self::bundle(['id' => 'a', 'policies' => [self::policy('p1')]]));
        $dedup = new DecisionDeduplicator(ttlMs: 50);
        self::assertTrue($dedup->checkAndMark('user-1', $hash));
        self::assertFalse($dedup->checkAndMark('user-1', $hash));
        self::assertTrue($dedup->checkAndMark('user-2', $hash));
        usleep(60_000);
        self::assertTrue($dedup->checkAndMark('user-1', $hash));
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * @param array<string, mixed> $context
     */
    private static function hash(ConfigBundle $config, array $context = [], ?ResolveOptions $options = null): string
    {
        return DecisionDeduplicator::hashDecision(self::decide($config, $context, options: $options));
    }

    /**
     * Decides for the parameter of layer `a`, if not told otherwise.
     *
     * @param array<string, mixed> $context
     * @param array<string, mixed> $defaults
     */
    private static function decide(
        ConfigBundle $config,
        array $context = [],
        array $defaults = ['a.value' => 0],
        ?ResolveOptions $options = null,
    ): DecisionResult {
        return ResolutionEngine::decide($config, ['userId' => 'user-1'] + $context, $defaults, $options);
    }

    private static function withMetadata(DecisionResult $decision, DecisionMetadata $metadata): DecisionResult
    {
        return new DecisionResult($decision->decisionId, $decision->assignments, $metadata);
    }

    /**
     * Every layer `x` has one parameter, `x.value`, with the default 0.
     *
     * @param array<string, mixed> ...$layers
     */
    private static function bundle(array ...$layers): ConfigBundle
    {
        return ConfigBundle::fromArray([
            'version' => 'v1',
            'orgId' => 'org_test',
            'projectId' => 'prj_test',
            'env' => 'production',
            'hashing' => ['unitKey' => 'userId', 'bucketCount' => 1000],
            'parameters' => array_map(static fn (array $layer): array => [
                'key' => $layer['id'] . '.value',
                'type' => 'number',
                'default' => 0,
                'layerId' => $layer['id'],
                'namespace' => $layer['id'],
            ], $layers),
            'layers' => $layers,
        ]);
    }

    /**
     * Gives everyone the `control` allocation, which changes no value.
     *
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private static function policy(string $id, array $changes = []): array
    {
        return $changes + [
            'id' => $id,
            'state' => 'running',
            'kind' => 'static',
            'conditions' => [],
            'allocations' => [self::allocation('control')],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function allocation(string $key): array
    {
        return ['id' => "id_{$key}", 'name' => ucfirst($key), 'key' => $key, 'bucketRange' => [0, 999], 'overrides' => []];
    }

    /**
     * Learns from `country`. `price` changes the probabilities, but is not logged.
     *
     * @return array<string, mixed>
     */
    private static function contextual(string $generatedAt = 'm1'): array
    {
        return self::policy('pol_ctx', [
            'kind' => 'adaptive',
            'contextLogging' => ['allowedFields' => ['country']],
            'contextualModel' => [
                'gamma' => 1,
                'actionProbabilityFloor' => 0.05,
                'defaultAllocationScore' => 0,
                'generatedAt' => $generatedAt,
                'coefficients' => [
                    'control' => [
                        'intercept' => 1,
                        'numeric' => [['key' => 'price', 'coef' => 0.001, 'missing' => 0]],
                        'categorical' => [],
                    ],
                ],
            ],
            'allocations' => [self::allocation('control'), self::allocation('treatment')],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function perProduct(string $resolutionMode): array
    {
        return self::policy('pol_entity', [
            'kind' => 'adaptive',
            'contextLogging' => ['allowedFields' => ['productId', 'position']],
            'entityConfig' => ['entityKeys' => ['productId'], 'resolutionMode' => $resolutionMode],
        ]);
    }
}
