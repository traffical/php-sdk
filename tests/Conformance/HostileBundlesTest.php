<?php

declare(strict_types=1);

namespace Traffical\Tests\Conformance;

use Http\Mock\Client as MockHttpClient;
use JsonException;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Traffical\Client;
use Traffical\ClientOptions;
use Traffical\Config\CachedConfigSource;
use Traffical\Config\ConfigSource;
use Traffical\Config\FileConfigSource;
use Traffical\Config\HttpConfigSource;
use Traffical\Engine\ResolutionEngine;
use Traffical\Tests\Support\Fixtures;
use Traffical\Tests\Support\SerializingCache;
use Traffical\Tests\Support\WarningsAsExceptions;
use Traffical\TrackOptions;
use Traffical\Types\ConfigBundle;
use Traffical\Types\MalformedBundleException;
use Traffical\Types\ServerResolveResponse;

/**
 * S11 host safety: runs every case of the sdk-spec `hostile_bundles.json`.
 * Whatever the bundle, header or context value, no exception and no warning may
 * reach the host.
 */
final class HostileBundlesTest extends TestCase
{
    use WarningsAsExceptions;

    private const FIXTURE = 'hostile_bundles.json';
    private const BUNDLE_VERSION = '2026-10-06T00:00:00.000Z';

    /**
     * @return iterable<string, array{0: array<string, mixed>|null}>
     */
    public static function bundleCases(): iterable
    {
        return self::cases('bundleCases');
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>|null}>
     */
    public static function refreshHintCases(): iterable
    {
        return self::cases('refreshHintCases');
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>|null}>
     */
    public static function dynamicCountCases(): iterable
    {
        return self::cases('dynamicCountCases');
    }

    /**
     * @param array<string, mixed>|null $case
     */
    #[DataProvider('bundleCases')]
    public function testFetchedBundle(?array $case): void
    {
        $case = self::requireCase($case);

        $this->runBundleCase($case, null);
    }

    /**
     * @param array<string, mixed>|null $case
     */
    #[DataProvider('bundleCases')]
    public function testBundleFromFile(?array $case): void
    {
        $case = self::requireCase($case);
        $path = (string) tempnam(sys_get_temp_dir(), 'traffical-hostile-');

        try {
            file_put_contents($path, $case['bundleJson']);
            $this->runBundleCase($case, new FileConfigSource($path));
        } finally {
            unlink($path);
        }
    }

    /**
     * A bundle that the application parses itself, to pass it as `localConfig`.
     *
     * @param array<string, mixed>|null $case
     */
    #[DataProvider('bundleCases')]
    public function testParsedBundle(?array $case): void
    {
        $case = self::requireCase($case);

        try {
            $bundle = ConfigBundle::fromJson($case['bundleJson']);
        } catch (MalformedBundleException | JsonException) { // The documented exceptions.
            $bundle = null;
        }

        self::assertSame($case['expect'] === 'accept', $bundle !== null);
    }

    /**
     * @param array<string, mixed>|null $case
     */
    #[DataProvider('refreshHintCases')]
    public function testRefreshHint(?array $case): void
    {
        $case = self::requireCase($case);
        $bundleJson = Fixtures::load(self::FIXTURE)['bundleCases'][0]['bundleJson'];
        $psr17 = new Psr17Factory();
        $http = new MockHttpClient();
        $http->setDefaultResponse(
            $psr17->createResponse(200)
                ->withHeader('X-Suggested-Refresh-Ms', $case['input'])
                ->withBody($psr17->createStream($bundleJson)),
        );
        $cache = new SerializingCache();
        $source = new HttpConfigSource('https://sdk.traffical.io', 'proj_test', 'production', 'key', $http, $psr17);

        self::assertNotNull((new CachedConfigSource($source, $cache, 'proj_test', 'production', 45))->load());

        // The shared cache entry is what paces the refresh. Its TTL is in seconds.
        $expectedMs = $case['expectMs'];
        self::assertSame([$expectedMs === null ? 45 : intdiv($expectedMs, 1000)], array_values($cache->ttls));
        self::assertSame($expectedMs, $source->suggestedRefreshMs());

        // The same hint in the body of a resolve response.
        $response = ServerResolveResponse::fromArray(['suggestedRefreshMs' => $case['input']]);
        self::assertSame($expectedMs, $response->suggestedRefreshMs);
    }

    /**
     * @param array<string, mixed>|null $case
     */
    #[DataProvider('dynamicCountCases')]
    public function testDynamicAllocationCount(?array $case): void
    {
        $case = self::requireCase($case);
        $bundle = ConfigBundle::fromArray([
            'version' => 'v1',
            'orgId' => 'org_test',
            'projectId' => 'proj_test',
            'env' => 'production',
            'hashing' => ['unitKey' => 'userId', 'bucketCount' => 1000],
            'parameters' => [['key' => 'reco.slot', 'type' => 'number', 'default' => 0, 'layerId' => 'layer_dynamic']],
            'layers' => [['id' => 'layer_dynamic', 'policies' => [[
                'id' => 'policy_dynamic',
                'state' => 'running',
                'kind' => 'adaptive',
                'conditions' => [],
                'allocations' => [],
                'entityConfig' => [
                    'entityKeys' => ['storeId'],
                    'resolutionMode' => 'bundle',
                    'dynamicAllocations' => ['countKey' => 'n'],
                ],
            ]]]],
        ]);

        $context = ['userId' => 'user-1', 'storeId' => 'store-1', 'n' => $case['value']];
        $layer = ResolutionEngine::decide($bundle, $context, ['reco.slot' => 0])->metadata->layers[0];

        if ($case['expectCount'] === null) {
            self::assertNull($layer->policyId, 'the policy is skipped');

            return;
        }

        // Without learned weights every allocation is equally likely, so the
        // logged probability shows how many allocations the SDK counted.
        self::assertSame('policy_dynamic', $layer->policyId);
        self::assertNotNull($layer->probability);
        self::assertSame($case['expectCount'], (int) round(1 / $layer->probability));
    }

    /**
     * The new bounds may not reject a bundle that the spec considers valid.
     */
    public function testEveryOtherSpecBundleIsAccepted(): void
    {
        $paths = glob(Fixtures::dir() . '/bundle_*.json') ?: [];
        self::assertNotEmpty($paths);

        foreach ($paths as $path) {
            $bundle = ConfigBundle::fromArray(Fixtures::load(basename($path)));
            self::assertNotSame('', $bundle->version, basename($path));
        }
    }

    /**
     * @param array<string, mixed> $case
     */
    private function runBundleCase(array $case, ?ConfigSource $source): void
    {
        $fixture = Fixtures::load(self::FIXTURE);
        $context = $fixture['context'];
        $defaults = $fixture['defaults'];

        $psr17 = new Psr17Factory();
        $http = new MockHttpClient();
        $http->setDefaultResponse(
            $psr17->createResponse(200)->withBody($psr17->createStream($case['bundleJson'])),
        );
        $client = new Client(new ClientOptions(
            orgId: 'org_test',
            projectId: 'proj_test',
            env: 'production',
            apiKey: 'key',
            httpClient: $http,
            requestFactory: $psr17,
            streamFactory: $psr17,
            configSource: $source,
        ));

        $params = $client->getParams($context, $defaults);
        $decision = $client->decide($context, $defaults);
        $client->trackExposure($decision);
        $client->track('purchase', ['currency' => 'EUR'], new TrackOptions(unitKey: 'user-1', value: 12.5));
        $client->close();

        self::assertSame($params, $decision->assignments);
        self::assertSame(array_keys($defaults), array_keys($decision->assignments));

        if ($case['expect'] === 'reject') {
            // The PHP SDK has no `reason`. No config version and no layers is
            // how a decision without a bundle looks.
            self::assertSame($defaults, $decision->assignments);
            self::assertSame([], $decision->metadata->layers);
            self::assertNull($decision->metadata->configVersion);
            self::assertNull($client->getConfigVersion());
        } else {
            self::assertSame(self::BUNDLE_VERSION, $decision->metadata->configVersion);
            self::assertCount(3, $decision->metadata->layers);
            foreach ($case['expectedAssignments'] ?? [] as $key => $value) {
                self::assertSame($value, $decision->assignments[$key]);
            }
            foreach ($decision->assignments as $value) {
                self::assertFalse(is_float($value) && !is_finite($value), 'a number that is not finite is absent');
            }
        }

        $expectedEvents = $case['expect'] === 'reject' ? ['track'] : ['decision', 'exposure', 'track'];
        self::assertSame($expectedEvents, array_column(self::sentEvents($http), 'type'));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function sentEvents(MockHttpClient $http): array
    {
        $events = [];
        foreach ($http->getRequests() as $request) {
            if ($request->getMethod() === 'POST') {
                $payload = json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR);
                array_push($events, ...$payload['events']);
            }
        }

        return $events;
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>|null}>
     */
    private static function cases(string $section): iterable
    {
        if (!Fixtures::has(self::FIXTURE)) {
            yield 'not in the pinned sdk-spec' => [null];

            return;
        }
        foreach (Fixtures::load(self::FIXTURE)[$section] as $case) {
            yield $case['name'] => [$case];
        }
    }

    /**
     * @param array<string, mixed>|null $case
     * @return array<string, mixed>
     */
    private static function requireCase(?array $case): array
    {
        if ($case === null) {
            self::markTestSkipped(
                self::FIXTURE . ' is not in the pinned sdk-spec — advance the submodule to enforce it.',
            );
        }

        return $case;
    }
}
