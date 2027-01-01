<?php

declare(strict_types=1);

namespace Traffical\Tests\Integration;

use GuzzleHttp\Psr7\HttpFactory;
use Http\Mock\Client as MockHttpClient;
use JsonSerializable;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\AbstractLogger;
use Psr\SimpleCache\CacheInterface;
use RuntimeException;
use Traffical\Client;
use Traffical\ClientOptions;
use Traffical\Config\ConfigSource;
use Traffical\Tests\Support\SerializingCache;
use Traffical\Tests\Support\WarningsAsExceptions;
use Traffical\TrackOptions;
use Traffical\Transport\EventTransport;
use Traffical\Types\BundleAllocation;
use Traffical\Types\BundleHashingConfig;
use Traffical\Types\BundleLayer;
use Traffical\Types\BundleParameter;
use Traffical\Types\BundlePolicy;
use Traffical\Types\ConfigBundle;
use Traffical\Types\DecisionResult;
use Traffical\Types\TrackableEvent;
use Traffical\Warehouse\CallableAssignmentLogger;

/**
 * S11 host safety, for what the sdk-spec `hostile_bundles.json` does not cover:
 * values from the application, `localConfig`, the shared cache, resolve
 * responses, and collaborators that throw.
 */
final class HostSafetyTest extends TestCase
{
    use WarningsAsExceptions;

    private const DEFAULTS = ['color' => 'grey', 'size' => 1];

    private MockHttpClient $http;

    protected function setUp(): void
    {
        $this->http = new MockHttpClient();
        $this->http->setDefaultResponse(self::json('{}'));
    }

    // =========================================================================
    // Values that have no JSON form
    // =========================================================================

    /**
     * @return iterable<string, array{0: mixed, 1: mixed}> The value, and what is sent for it.
     */
    public static function valuesWithoutJsonForm(): iterable
    {
        yield 'NAN' => [NAN, null];
        yield 'INF' => [INF, null];
        yield '-INF' => [-INF, null];
        yield 'nested' => [['a' => [1, NAN], 'b' => 'kept'], ['a' => [1, null], 'b' => 'kept']];
        yield 'invalid UTF-8' => ["a\xB1b", "a\u{FFFD}b"];
        yield 'resource' => [STDIN, null];
        yield 'object with a NAN' => [(object) ['a' => NAN, 'b' => 1], ['a' => null, 'b' => 1]];

        yield 'JsonSerializable that throws' => [new class () implements JsonSerializable {
            public function jsonSerialize(): never
            {
                throw new RuntimeException('not loaded');
            }
        }, null];

        $array = ['b' => 1];
        $array['self'] = &$array;
        yield 'array that contains itself' => [$array, ['b' => 1, 'self' => ['b' => 1, 'self' => null]]];

        $object = (object) ['b' => 1];
        $object->self = $object;
        yield 'object that contains itself' => [$object, ['b' => 1, 'self' => null]];
    }

    #[DataProvider('valuesWithoutJsonForm')]
    public function testTrackKeepsTheEventAndTheRestOfTheBatch(mixed $value, mixed $sent): void
    {
        $client = $this->client();

        $client->track('before', ['ok' => 1]);
        $client->track('hostile', ['bad' => $value, 'ok' => 2]);
        $client->track('after', ['ok' => 3]);
        $client->flushEvents();

        $events = $this->sentEvents();
        self::assertSame(['before', 'hostile', 'after'], array_column($events, 'event'));
        self::assertSame([['ok' => 1], ['bad' => $sent, 'ok' => 2], ['ok' => 3]], array_column($events, 'properties'));
    }

    #[DataProvider('valuesWithoutJsonForm')]
    public function testDecideWithAHostileContextAndDefault(mixed $value, mixed $sent): void
    {
        $client = $this->client(['localConfig' => self::bundle()]);
        $defaults = self::DEFAULTS + ['unknown' => $value];

        $decision = $client->decide(['userId' => 'user-1', 'logged' => $value], $defaults);
        $client->trackExposure($decision);
        $client->flushEvents();

        self::assertSame('blue', $decision->assignments['color']);
        $events = $this->sentEvents();
        self::assertSame(['decision', 'exposure'], array_column($events, 'type'));
        foreach ($events as $event) {
            self::assertSame(['logged' => $sent], $event['context']);
            self::assertSame(['color' => 'blue', 'size' => 1, 'unknown' => $sent], $event['assignments']);
        }
    }

    public function testTrackValuesThatAreNotFiniteAreSentAsNull(): void
    {
        $client = $this->client();

        $client->track('a', null, new TrackOptions(value: NAN, values: ['x' => INF, 'y' => 2]));
        $client->track('b', ['value' => NAN]);
        $client->flushEvents();

        [$a, $b] = $this->sentEvents();
        self::assertNull($a['value']);
        self::assertEquals(['x' => null, 'y' => 2], $a['values']);
        self::assertNull($b['value']);
    }

    /**
     * @return iterable<string, array{0: int, 1: mixed}>
     */
    public static function deepValues(): iterable
    {
        yield 'deeper than json_encode() allows' => [2000, 'end'];

        $object = new \stdClass();
        for ($i = 0; $i < 400; $i++) {
            $object = (object) ['a' => $object];
        }
        yield 'deep only together with the object in it' => [400, $object];
    }

    #[DataProvider('deepValues')]
    public function testADeepValueDoesNotCostTheEvent(int $depth, mixed $value): void
    {
        for ($i = 0; $i < $depth; $i++) {
            $value = [$value];
        }
        $client = $this->client();

        $client->track('deep', ['deep' => $value, 'ok' => 1]);
        $client->track('after');
        $client->flushEvents();

        $events = $this->sentEvents();
        self::assertSame(['deep', 'after'], array_column($events, 'event'));
        self::assertSame(1, $events[0]['properties']['ok']);
    }

    // =========================================================================
    // Numbers in a bundle
    // =========================================================================

    public function testAParameterDefaultOrOverrideThatIsNotFiniteIsAbsent(): void
    {
        $json = json_encode(self::bundleData(), JSON_THROW_ON_ERROR);
        $json = str_replace(['"default":5', '"color":"blue"'], ['"default":1e400', '"color":1e400'], $json, $count);
        self::assertSame(2, $count);

        $client = $this->client(['localConfig' => ConfigBundle::fromJson($json)]);

        self::assertSame(
            ['color' => 'red', 'size' => 1],
            $client->getParams(['userId' => 'user-1'], self::DEFAULTS),
            'the bundle default and the default of the caller',
        );
    }

    public function testAContextualModelWithoutUsableNumbersFallsBackToTheBuckets(): void
    {
        foreach (['gamma', 'actionProbabilityFloor', 'defaultAllocationScore'] as $field) {
            $model = [
                'gamma' => 1.0,
                'actionProbabilityFloor' => 0.1,
                'defaultAllocationScore' => 0.0,
                'coefficients' => [],
            ];
            $data = self::bundleData();
            $data['layers'][0]['policies'][0]['contextualModel'] = [$field => 'NaN'] + $model;
            $client = $this->client(['localConfig' => ConfigBundle::fromArray($data)]);

            $layer = $client->decide(['userId' => 'user-1'], self::DEFAULTS)->metadata->layers[0];

            self::assertSame('blue', $layer->allocationName, $field);
            self::assertNull($layer->probability, $field);
        }
    }

    /**
     * @return iterable<string, array{0: mixed, 1: bool}>
     */
    public static function eligibleBucketRanges(): iterable
    {
        yield 'object, inside' => [['start' => 0, 'end' => 999], true];
        yield 'object, outside' => [['start' => 1000, 'end' => 1999], false];
        yield 'array, inside' => [[0, 999], true];
        yield 'array, outside' => [[1000, 1999], false];
        yield 'not numbers' => [['start' => 'NaN', 'end' => 'Infinity'], true];
        yield 'one bound' => [[1000], true];
    }

    #[DataProvider('eligibleBucketRanges')]
    public function testEligibleBucketRange(mixed $range, bool $matches): void
    {
        $data = self::bundleData();
        $data['layers'][0]['policies'][0]['eligibleBucketRange'] = $range;
        $client = $this->client(['localConfig' => ConfigBundle::fromArray($data)]);

        $params = $client->getParams(['userId' => 'user-1'], self::DEFAULTS);

        self::assertSame($matches ? 'blue' : 'red', $params['color']);
    }

    /**
     * A policy whose rollout is set to 0% is served with ranges that end before
     * they start. It may not take all other policies with it.
     */
    public function testAnEmptyBucketRangeMatchesNobody(): void
    {
        foreach ([[0, -1], [500, 499]] as $range) {
            $data = self::bundleData();
            $data['layers'][0]['policies'][0]['allocations'][0]['bucketRange'] = $range;
            $client = $this->client(['localConfig' => ConfigBundle::fromArray($data)]);

            for ($i = 0; $i < 500; $i++) {
                $decision = $client->decide(['userId' => "user-{$i}"], self::DEFAULTS);
                self::assertSame('red', $decision->assignments['color'], 'the bundle default');
                self::assertNull($decision->metadata->layers[0]->policyId);
            }
        }
    }

    // =========================================================================
    // localConfig and config sources
    // =========================================================================

    /**
     * Bundles that the application built itself, so no parser checked them.
     *
     * @return iterable<string, array{0: ConfigBundle}>
     */
    public static function unusableBundles(): iterable
    {
        yield 'no buckets' => [self::builtBundle(bucketCount: 0)];
        yield 'too many buckets' => [self::builtBundle(bucketCount: PHP_INT_MAX)];
        yield 'blank unit key' => [self::builtBundle(unitKey: '  ')];
        yield 'inverted range' => [self::builtBundle(bucketRange: [10, 5])];
        yield 'negative range' => [self::builtBundle(bucketRange: [-5, 5])];
        yield 'range without an end' => [self::builtBundle(bucketRange: [0])];
        yield 'allocation that is an array' => [self::builtBundle(allocations: [['name' => 'blue']])];
        yield 'allocations with keys' => [self::builtBundle(allocations: ['a' => self::allocation([0, 9])])];
    }

    #[DataProvider('unusableBundles')]
    public function testAnUnusableLocalConfigIsDiscarded(ConfigBundle $bundle): void
    {
        $client = $this->client(['localConfig' => $bundle]);

        self::assertNothingResolved($client->decide(['userId' => 'user-1'], self::DEFAULTS));
        self::assertNull($client->getConfigVersion());
    }

    #[DataProvider('unusableBundles')]
    public function testAnUnusableBundleFromACustomSourceKeepsTheLastGoodOne(ConfigBundle $bundle): void
    {
        $source = new class ([self::bundle(), $bundle]) implements ConfigSource {
            /** @param list<ConfigBundle> $bundles */
            public function __construct(private array $bundles)
            {
            }

            public function load(): ?ConfigBundle
            {
                return array_shift($this->bundles);
            }
        };
        $client = $this->client(['configSource' => $source]);

        self::assertSame('blue', $client->getParams(['userId' => 'user-1'], self::DEFAULTS)['color']);
        $client->refreshConfig();
        self::assertSame('blue', $client->getParams(['userId' => 'user-1'], self::DEFAULTS)['color']);
        self::assertSame('v1', $client->getConfigVersion());
    }

    // =========================================================================
    // Shared cache
    // =========================================================================

    /**
     * @return iterable<string, array{0: string}> The serialized cache entry.
     */
    public static function unusableCacheEntries(): iterable
    {
        foreach (self::unusableBundles() as $name => [$bundle]) {
            yield $name => [serialize($bundle)];
        }
        yield 'not a bundle' => [serialize(['version' => 'v1'])];
        yield 'class that does not exist' => ['O:7:"Missing":0:{}'];
        yield 'not serialized' => ['garbage'];

        // What a version of the SDK without these properties has written.
        yield 'bundle without layers' => [self::withoutLastProperties(self::bundle(), ConfigBundle::class, 2)];
        $json = serialize(self::bundle());
        yield 'policy without its last property' => [
            str_replace(
                serialize(self::bundle()->layers[0]->policies[0]),
                self::withoutLastProperties(self::bundle()->layers[0]->policies[0], BundlePolicy::class, 1),
                $json,
            ),
        ];
    }

    #[DataProvider('unusableCacheEntries')]
    public function testAnUnusableCacheEntryIsDeletedAndFetchedAgain(string $entry): void
    {
        $cache = $this->cacheWith($entry);
        $this->http->setDefaultResponse(self::json(json_encode(self::bundleData(), JSON_THROW_ON_ERROR)));

        $params = $this->client(['cache' => $cache])->getParams(['userId' => 'user-1'], self::DEFAULTS);

        self::assertSame('blue', $params['color']);
        self::assertSame(array_keys($cache->entries), $cache->deleted);
        self::assertNotSame([$entry], array_values($cache->entries), 'replaced');

        // The next process reads the new entry.
        $this->http->reset();
        self::assertSame('blue', $this->client(['cache' => $cache])->getParams(['userId' => 'user-1'], self::DEFAULTS)['color']);
        self::assertCount(0, $this->http->getRequests());
    }

    #[DataProvider('unusableCacheEntries')]
    public function testAnUnusableCacheEntryIsDeletedEvenIfTheFetchFails(string $entry): void
    {
        $cache = $this->cacheWith($entry);
        $this->http->setDefaultResponse((new Psr17Factory())->createResponse(500));

        self::assertNothingResolved($this->client(['cache' => $cache])->decide(['userId' => 'user-1'], self::DEFAULTS));
        self::assertSame([], $cache->entries);
    }

    public function testACacheThatThrowsDoesNotStopTheSdk(): void
    {
        $cache = $this->createMock(CacheInterface::class);
        $cache->method(self::anything())->willThrowException(new RuntimeException('connection refused'));
        $this->http->setDefaultResponse(self::json(json_encode(self::bundleData(), JSON_THROW_ON_ERROR)));
        $rows = 0;

        $client = $this->client([
            'cache' => $cache,
            'assignmentLogger' => new CallableAssignmentLogger(function () use (&$rows): void {
                $rows++;
            }),
        ]);

        self::assertSame('blue', $client->decide(['userId' => 'user-1'], self::DEFAULTS)->assignments['color']);
        self::assertSame(1, $rows);
    }

    // =========================================================================
    // Server mode
    // =========================================================================

    public function testServerModeSendsAContextWithoutJsonFormAndKeepsUnitsApart(): void
    {
        $this->http->addResponse(self::json(self::resolveResponse('red')));
        $this->http->addResponse(self::json(self::resolveResponse('green')));
        $client = $this->client(['evaluationMode' => 'server']);

        $first = $client->getParams(['userId' => 'user-1', 'score' => NAN], self::DEFAULTS);
        $second = $client->getParams(['userId' => 'user-2', 'score' => NAN], self::DEFAULTS);

        self::assertSame('red', $first['color']);
        self::assertSame('green', $second['color'], 'not the assignments of user-1');
        self::assertSame(
            [['userId' => 'user-1', 'score' => null], ['userId' => 'user-2', 'score' => null]],
            array_map(
                static fn ($request): array => json_decode((string) $request->getBody(), true)['context'],
                $this->http->getRequests(),
            ),
        );
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function unusableResolveResponses(): iterable
    {
        yield 'empty' => [''];
        yield 'not JSON' => ['<html>'];
        yield 'null' => ['null'];
        yield 'string' => ['"ok"'];
        yield 'assignments is a string' => ['{"assignments":"x","metadata":{}}'];
        yield 'metadata is a number' => ['{"assignments":{},"metadata":5}'];
        yield 'layers is a string' => ['{"assignments":{},"metadata":{"layers":"x"}}'];
        yield 'layer is a number' => ['{"assignments":{},"metadata":{"layers":[5]}}'];
    }

    #[DataProvider('unusableResolveResponses')]
    public function testAnUnusableResolveResponseFallsBackToLocalConfig(string $body): void
    {
        $this->http->setDefaultResponse(self::json($body));
        $client = $this->client(['evaluationMode' => 'server', 'localConfig' => self::bundle()]);

        self::assertSame('blue', $client->getParams(['userId' => 'user-1'], self::DEFAULTS)['color']);
        self::assertSame('blue', $client->decide(['userId' => 'user-1'], self::DEFAULTS)->assignments['color']);
    }

    public function testNumbersInAResolveResponseThatAreNotUsableAreAbsent(): void
    {
        $this->http->setDefaultResponse(self::json(
            '{"decisionId":"dec_1","stateVersion":"s1","suggestedRefreshMs":0,"assignments":{"color":"red","size":1e400},'
            . '"metadata":{"unitKeyValue":"user-1","layers":[{"layerId":"l","bucket":1e20,"probability":"NaN"}]}}',
        ));

        $decision = $this->client(['evaluationMode' => 'server'])->decide(['userId' => 'user-1'], self::DEFAULTS);

        self::assertSame(['color' => 'red', 'size' => 1], $decision->assignments);
        self::assertSame(-1, $decision->metadata->layers[0]->bucket);
        self::assertNull($decision->metadata->layers[0]->probability);
    }

    public function testTheServerCacheIsBounded(): void
    {
        $this->http->setDefaultResponse(self::json(self::resolveResponse('red')));
        $client = $this->client(['evaluationMode' => 'server']);

        for ($i = 0; $i <= 1000; $i++) {
            $client->getParams(['userId' => "user-{$i}"], self::DEFAULTS);
        }
        $client->getParams(['userId' => 'user-1000'], self::DEFAULTS);
        self::assertCount(1001, $this->http->getRequests(), 'the newest is cached');
        $client->getParams(['userId' => 'user-0'], self::DEFAULTS);
        self::assertCount(1002, $this->http->getRequests(), 'the oldest was dropped');
    }

    // =========================================================================
    // Delivery
    // =========================================================================

    public function testARejectedBatchIsDropped(): void
    {
        $this->http->setDefaultResponse((new Psr17Factory())->createResponse(400));
        $client = $this->client(['batchSize' => 2]);

        for ($i = 0; $i < 10; $i++) {
            $client->track("event-{$i}");
        }
        $client->flushEvents();

        self::assertCount(5, $this->http->getRequests());
        self::assertSame(
            array_map(static fn (int $i): string => "event-{$i}", range(0, 9)),
            array_column($this->sentEvents(), 'event'),
            'each event is sent once',
        );
    }

    public function testAnApiKeyThatIsNotAValidHeader(): void
    {
        foreach (['bundle', 'server'] as $mode) {
            $client = $this->client([
                'apiKey' => "line 1\nline 2",
                'evaluationMode' => $mode,
                'localConfig' => self::bundle(),
            ]);

            self::assertSame('blue', $client->decide(['userId' => 'user-1'], self::DEFAULTS)->assignments['color']);
            $client->track('purchase');
            $client->close();
            self::assertCount(0, $this->http->getRequests());
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: string}> The evaluation mode and the API key.
     */
    public static function keysThatAreRefusedAsHeader(): iterable
    {
        foreach (['bundle', 'server'] as $mode) {
            yield "{$mode}, line break at the end" => [$mode, "sk_secret\n"];
            yield "{$mode}, line break and a space" => [$mode, " sk_secret\n "];
            yield "{$mode}, line break inside" => [$mode, "sk_\nsecret"];
        }
    }

    /**
     * The message of the HTTP library can contain the header it refuses.
     */
    #[DataProvider('keysThatAreRefusedAsHeader')]
    public function testTheApiKeyIsNotLogged(string $mode, string $apiKey): void
    {
        // Stands for an HTTP client that refuses it with a PSR-18 exception.
        $refusesAsClient = new class ($apiKey) implements RequestFactoryInterface {
            public function __construct(private readonly string $apiKey)
            {
            }

            public function createRequest(string $method, $uri): RequestInterface
            {
                throw new class ("Refused: Bearer {$this->apiKey}") extends RuntimeException implements ClientExceptionInterface {
                };
            }
        };
        $logger = new class () extends AbstractLogger {
            /** @var list<string> */
            public array $errors = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->errors[] = $message . ' ' . ($context['error'] ?? '');
            }
        };

        foreach ([new HttpFactory(), $refusesAsClient] as $requestFactory) {
            $logger->errors = [];
            $client = $this->client([
                'apiKey' => $apiKey,
                'evaluationMode' => $mode,
                'localConfig' => self::bundle(),
                'logger' => $logger,
                'requestFactory' => $requestFactory,
            ]);
            $client->decide(['userId' => 'user-1'], self::DEFAULTS);
            $client->close();

            self::assertCount(2, $logger->errors, 'the config or resolve request, and the event batch');
            foreach ($logger->errors as $error) {
                self::assertStringNotContainsString('secret', $error);
                self::assertStringContainsString('[API key]', $error);
            }
        }
    }

    public function testCollaboratorsThatThrow(): void
    {
        $fail = static function (): never {
            throw new RuntimeException('broken');
        };
        $attempts = 0;
        $client = $this->client([
            'localConfig' => self::bundle(layers: 2),
            'logger' => new class () extends AbstractLogger {
                public function log($level, string|\Stringable $message, array $context = []): void
                {
                    throw new RuntimeException('disk full');
                }
            },
            'assignmentLogger' => new CallableAssignmentLogger(function () use (&$attempts, $fail): void {
                $attempts++;
                $fail();
            }),
            'eventTransport' => new class ($fail) implements EventTransport {
                public function __construct(private readonly \Closure $fail)
                {
                }

                public function log(TrackableEvent $event): void
                {
                    ($this->fail)();
                }

                public function flush(): void
                {
                    ($this->fail)();
                }
            },
        ]);

        $decision = $client->decide(['userId' => 'user-1'], self::DEFAULTS);
        self::assertSame('blue', $decision->assignments['color']);
        self::assertSame(2, $attempts, 'the failure of one entry does not cost the next');

        $client->trackExposure($decision);
        $client->track('purchase');
        $client->flushEvents();
        $client->close();
    }

    public function testAnUnexpectedErrorLeadsToTheDefaults(): void
    {
        $clock = $this->createMock(\Psr\Clock\ClockInterface::class);
        $clock->method('now')->willThrowException(new RuntimeException('no clock'));
        $client = $this->client(['localConfig' => self::bundle(), 'clock' => $clock]);

        $decision = $client->decide(['userId' => 'user-1'], self::DEFAULTS);
        $client->trackExposure($decision);
        $client->track('purchase');
        $client->close();

        self::assertNothingResolved($decision);
        self::assertSame([], $this->sentEvents());
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    private static function assertNothingResolved(DecisionResult $decision): void
    {
        self::assertSame(self::DEFAULTS, $decision->assignments);
        self::assertSame([], $decision->metadata->layers);
        self::assertNull($decision->metadata->configVersion);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function client(array $options = []): Client
    {
        $psr17 = new Psr17Factory();

        return new Client(new ClientOptions(...$options + [
            'orgId' => 'org_test',
            'projectId' => 'proj_test',
            'env' => 'production',
            'apiKey' => 'key',
            'httpClient' => $this->http,
            'requestFactory' => $psr17,
            'streamFactory' => $psr17,
        ]));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sentEvents(): array
    {
        $events = [];
        foreach ($this->http->getRequests() as $request) {
            if (str_ends_with($request->getUri()->getPath(), '/events/batch')) {
                $payload = json_decode((string) $request->getBody(), true, 2048, JSON_THROW_ON_ERROR);
                array_push($events, ...$payload['events']);
            }
        }

        return $events;
    }

    private static function json(string $body): ResponseInterface
    {
        $psr17 = new Psr17Factory();

        return $psr17->createResponse(200)->withBody($psr17->createStream($body));
    }

    private static function resolveResponse(string $color): string
    {
        return json_encode([
            'decisionId' => 'dec_1',
            'stateVersion' => 's1',
            'assignments' => ['color' => $color],
            'metadata' => ['timestamp' => 't', 'unitKeyValue' => 'u', 'layers' => []],
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * A cache in which the entry of the client's config is the given string.
     */
    private function cacheWith(string $entry): SerializingCache
    {
        $cache = new SerializingCache();
        $this->http->setDefaultResponse(self::json(json_encode(self::bundleData(), JSON_THROW_ON_ERROR)));
        $this->client(['cache' => $cache])->getConfigVersion();
        $this->http->reset();
        self::assertCount(1, $cache->entries);
        $cache->entries = array_fill_keys(array_keys($cache->entries), $entry);

        return $cache;
    }

    /**
     * Everybody gets the allocation "blue", in each layer.
     *
     * @return array<string, mixed>
     */
    private static function bundleData(int $layers = 1): array
    {
        return [
            'version' => 'v1',
            'orgId' => 'org_test',
            'projectId' => 'proj_test',
            'env' => 'production',
            'hashing' => ['unitKey' => 'userId', 'bucketCount' => 1000],
            'parameters' => [
                ['key' => 'color', 'type' => 'string', 'default' => 'red', 'layerId' => 'layer_0', 'namespace' => 'main'],
                ['key' => 'size', 'type' => 'number', 'default' => 5, 'layerId' => 'layer_none', 'namespace' => 'main'],
            ],
            'layers' => array_map(static fn (int $i): array => ['id' => "layer_{$i}", 'policies' => [[
                'id' => "policy_{$i}",
                'state' => 'running',
                'kind' => 'static',
                'conditions' => [],
                'allocations' => [['name' => 'blue', 'bucketRange' => [0, 999], 'overrides' => ['color' => 'blue', 'size' => 1]]],
                'contextLogging' => ['allowedFields' => ['logged']],
            ]]], range(0, $layers - 1)),
        ];
    }

    private static function bundle(int $layers = 1): ConfigBundle
    {
        return ConfigBundle::fromArray(self::bundleData($layers));
    }

    /**
     * @param array<mixed> $bucketRange
     * @param array<mixed>|null $allocations
     */
    private static function builtBundle(
        string $unitKey = 'userId',
        int $bucketCount = 1000,
        array $bucketRange = [0, 999],
        ?array $allocations = null,
    ): ConfigBundle {
        return new ConfigBundle(
            version: 'bad',
            orgId: 'org_test',
            projectId: 'proj_test',
            env: 'production',
            hashing: new BundleHashingConfig($unitKey, $bucketCount),
            parameters: [new BundleParameter('color', 'string', 'red', 'layer_0', 'main')],
            layers: [new BundleLayer('layer_0', [new BundlePolicy(
                id: 'policy_0',
                state: 'running',
                kind: 'static',
                allocations: $allocations ?? [self::allocation($bucketRange)],
                conditions: [],
            )])],
        );
    }

    /**
     * @param array<mixed> $bucketRange
     */
    private static function allocation(array $bucketRange): BundleAllocation
    {
        return new BundleAllocation(id: null, name: 'blue', bucketRange: $bucketRange, overrides: ['color' => 'blue']);
    }

    /**
     * Serializes an object as if its class had fewer properties.
     *
     * @param class-string $class
     */
    private static function withoutLastProperties(object $object, string $class, int $count): string
    {
        $properties = array_slice(get_object_vars($object), 0, -$count);
        $body = implode('', array_map(
            static fn (string $name, mixed $value): string => serialize($name) . serialize($value),
            array_keys($properties),
            $properties,
        ));

        return sprintf('O:%d:"%s":%d:{%s}', strlen($class), $class, count($properties), $body);
    }
}
