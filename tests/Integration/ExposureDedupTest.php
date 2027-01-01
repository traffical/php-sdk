<?php

declare(strict_types=1);

namespace Traffical\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Traffical\Client;
use Traffical\ClientOptions;
use Traffical\Config\ConfigSource;
use Traffical\Transport\EventTransport;
use Traffical\Types\ConfigBundle;
use Traffical\Types\ExposureEvent;
use Traffical\Types\TrackableEvent;

/**
 * Exposure events of one client instance that outlives an experiment.
 *
 * Experiments in one layer often reuse allocation names such as "Control". An
 * exposure to the first experiment says nothing about the second one.
 */
final class ExposureDedupTest extends TestCase
{
    private const UNITS = 1000;

    public function testASecondExperimentInTheSameLayerReportsItsExposures(): void
    {
        $transport = self::recordingTransport();
        $client = self::client($transport, self::bundle('v1', 'pol_first'), self::bundle('v2', 'pol_second'));

        $first = self::exposeAll($client);
        self::assertSame($first, self::exposuresIn($transport->events));
        $transport->events = [];

        $client->refreshConfig();
        $second = self::exposeAll($client);

        self::assertSame(['pol_second Control', 'pol_second Treatment'], array_keys($second));
        self::assertGreaterThan(self::UNITS * 0.4, min($second));
        self::assertSame($second, self::exposuresIn($transport->events));
    }

    public function testAnUnchangedAllocationIsReportedOnceAcrossRefreshes(): void
    {
        $transport = self::recordingTransport();
        $client = self::client($transport, self::bundle('v1', 'pol_first'), self::bundle('v2', 'pol_first'));

        self::exposeAll($client);
        self::exposeAll($client);
        $client->refreshConfig();
        self::assertSame('v2', $client->getConfigVersion());
        self::exposeAll($client);

        self::assertSame(self::UNITS, array_sum(self::exposuresIn($transport->events)));
    }

    /**
     * Decides and exposes once for every unit.
     *
     * @return array<string, int> Units per policy and allocation.
     */
    private static function exposeAll(Client $client): array
    {
        $assigned = [];
        for ($i = 0; $i < self::UNITS; $i++) {
            $decision = $client->decide(['userId' => "user-{$i}"], ['ui.color' => 'red']);
            $client->trackExposure($decision);
            $layer = $decision->metadata->layers[0];
            $assigned[] = "{$layer->policyId} {$layer->allocationName}";
        }

        return self::tally($assigned);
    }

    /**
     * @param list<TrackableEvent> $events
     * @return array<string, int> Exposure events per policy and allocation.
     */
    private static function exposuresIn(array $events): array
    {
        $exposed = [];
        foreach ($events as $event) {
            if ($event instanceof ExposureEvent) {
                self::assertCount(1, $event->layers);
                $exposed[] = "{$event->layers[0]->policyId} {$event->layers[0]->allocationName}";
            }
        }

        return self::tally($exposed);
    }

    /**
     * @param list<string> $names
     * @return array<string, int>
     */
    private static function tally(array $names): array
    {
        $counts = array_count_values($names);
        ksort($counts);

        return $counts;
    }

    private static function bundle(string $version, string $policyId): ConfigBundle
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
            'layers' => [['id' => 'layer_ui', 'policies' => [[
                'id' => $policyId,
                'state' => 'running',
                'kind' => 'static',
                'conditions' => [],
                'allocations' => [
                    ['name' => 'Control', 'bucketRange' => [0, 499], 'overrides' => ['ui.color' => 'blue']],
                    ['name' => 'Treatment', 'bucketRange' => [500, 999], 'overrides' => ['ui.color' => 'green']],
                ],
            ]]]],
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
