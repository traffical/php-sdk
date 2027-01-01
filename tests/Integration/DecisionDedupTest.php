<?php

declare(strict_types=1);

namespace Traffical\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Traffical\Client;
use Traffical\ClientOptions;
use Traffical\Config\ConfigSource;
use Traffical\Transport\EventTransport;
use Traffical\Types\ConfigBundle;
use Traffical\Types\DecisionEvent;
use Traffical\Types\DecisionResult;
use Traffical\Types\TrackableEvent;

/**
 * Decision events of one client instance that outlives a change for its units.
 *
 * When an experiment starts, or a unit becomes eligible for one, every
 * allocation has to be reported. A control group usually gets the values it had
 * before, so the values alone do not tell its new decision from the old one.
 */
final class DecisionDedupTest extends TestCase
{
    private const UNITS = 1000;

    public function testAnExperimentThatStartsReportsItsControlGroupToo(): void
    {
        $transport = self::recordingTransport();
        $client = self::client($transport, self::bundle('v1', []), self::bundle('v2', [self::experiment()]));

        self::decideForAll($client);
        self::assertSame(['none' => self::UNITS], self::allocationsOf($transport->events));
        $transport->events = [];

        $client->refreshConfig();
        $assigned = self::decideForAll($client);

        self::assertBothGroupsAreLarge($assigned);
        self::assertSame($assigned, self::allocationsOf($transport->events));
    }

    public function testUnitsThatBecomeEligibleAreReportedForEveryAllocation(): void
    {
        $transport = self::recordingTransport();
        $client = self::client($transport, self::bundle('v1', [
            self::experiment([['field' => 'page', 'op' => 'eq', 'value' => 'checkout']]),
        ]));

        self::decideForAll($client, ['page' => 'home']);
        self::assertSame(['none' => self::UNITS], self::allocationsOf($transport->events));
        $transport->events = [];

        $assigned = self::decideForAll($client, ['page' => 'checkout']);

        self::assertBothGroupsAreLarge($assigned);
        self::assertSame($assigned, self::allocationsOf($transport->events));
    }

    public function testAnUnchangedOutcomeIsReportedOnceAcrossRefreshes(): void
    {
        $transport = self::recordingTransport();
        $client = self::client(
            $transport,
            self::bundle('v1', [self::experiment()]),
            self::bundle('v2', [self::experiment()]),
        );

        self::decideForAll($client);
        self::decideForAll($client);
        $client->refreshConfig();
        self::assertSame('v2', $client->getConfigVersion());
        self::decideForAll($client);

        self::assertCount(self::UNITS, $transport->events);
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Decides once for every unit, and counts the units per allocation.
     *
     * @param array<string, mixed> $context
     * @return array<string, int>
     */
    private static function decideForAll(Client $client, array $context = []): array
    {
        $decisions = [];
        for ($i = 0; $i < self::UNITS; $i++) {
            $decisions[] = $client->decide(['userId' => "user-{$i}"] + $context, ['ui.color' => 'red']);
        }

        return self::countAllocations(array_map(
            static fn (DecisionResult $decision): array => $decision->metadata->layers,
            $decisions,
        ));
    }

    /**
     * @param list<TrackableEvent> $events
     * @return array<string, int>
     */
    private static function allocationsOf(array $events): array
    {
        $layers = [];
        foreach ($events as $event) {
            self::assertInstanceOf(DecisionEvent::class, $event);
            $layers[] = $event->layers;
        }

        return self::countAllocations($layers);
    }

    /**
     * @param list<list<\Traffical\Types\LayerResolution>> $layersPerDecision
     * @return array<string, int>
     */
    private static function countAllocations(array $layersPerDecision): array
    {
        $counts = array_count_values(array_map(
            static fn (array $layers): string => $layers[0]->allocationName ?? 'none',
            $layersPerDecision,
        ));
        ksort($counts);

        return $counts;
    }

    /**
     * @param array<string, int> $assigned
     */
    private static function assertBothGroupsAreLarge(array $assigned): void
    {
        self::assertSame(['Control', 'Treatment'], array_keys($assigned));
        self::assertGreaterThan(self::UNITS * 0.4, min($assigned));
    }

    /**
     * A 50/50 test. Control has the same value as the parameter default.
     *
     * @param list<array<string, mixed>> $conditions
     * @return array<string, mixed>
     */
    private static function experiment(array $conditions = []): array
    {
        return [
            'id' => 'pol_color',
            'key' => 'color-test',
            'state' => 'running',
            'kind' => 'static',
            'conditions' => $conditions,
            'allocations' => [
                ['id' => 'a0', 'name' => 'Control', 'key' => 'control', 'bucketRange' => [0, 499], 'overrides' => ['ui.color' => 'blue']],
                ['id' => 'a1', 'name' => 'Treatment', 'key' => 'treatment', 'bucketRange' => [500, 999], 'overrides' => ['ui.color' => 'green']],
            ],
        ];
    }

    /**
     * @param list<array<string, mixed>> $policies
     */
    private static function bundle(string $version, array $policies): ConfigBundle
    {
        return ConfigBundle::fromArray([
            'version' => $version,
            'orgId' => 'org_test',
            'projectId' => 'prj_test',
            'env' => 'production',
            'hashing' => ['unitKey' => 'userId', 'bucketCount' => 1000],
            'parameters' => [
                ['key' => 'ui.color', 'type' => 'string', 'default' => 'blue', 'layerId' => 'layer_ui', 'namespace' => 'ui'],
            ],
            'layers' => [['id' => 'layer_ui', 'policies' => $policies]],
        ]);
    }

    /**
     * A client that loads one bundle after the other, one per refresh.
     */
    private static function client(EventTransport $transport, ConfigBundle ...$bundles): Client
    {
        return new Client(new ClientOptions(
            orgId: 'org_test',
            projectId: 'prj_test',
            env: 'production',
            apiKey: 'sdk_test',
            configSource: new class (array_values($bundles)) implements ConfigSource {
                /** @param list<ConfigBundle> $bundles */
                public function __construct(private array $bundles)
                {
                }

                public function load(): ?ConfigBundle
                {
                    return array_shift($this->bundles);
                }
            },
            eventTransport: $transport,
        ));
    }

    /**
     * @return EventTransport&object{events: list<TrackableEvent>}
     */
    private static function recordingTransport(): EventTransport
    {
        return new class () implements EventTransport {
            /** @var list<TrackableEvent> */
            public array $events = [];

            public function log(TrackableEvent $event): void
            {
                $this->events[] = $event;
            }

            public function flush(): void
            {
            }
        };
    }
}
