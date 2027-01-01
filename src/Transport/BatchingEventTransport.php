<?php

declare(strict_types=1);

namespace Traffical\Transport;

use Http\Discovery\Psr17FactoryDiscovery;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Traffical\Http\HttpClientFactory;
use Traffical\Support\ApiKeyRedactor;
use Traffical\Support\Json;
use Traffical\Types\TrackableEvent;

/**
 * Buffers events in memory and POSTs them to /v1/events/batch via a PSR-18
 * client. Auto-flushes once the batch size is reached; otherwise the host
 * flushes on shutdown (see {@see \Traffical\Client}). Delivery is
 * fire-and-forget: transient failures are logged via PSR-3 and never thrown,
 * and an HTTP 401 permanently disables delivery for the process (S8 auth
 * kill-switch) rather than retrying a credential that will never succeed.
 */
final class BatchingEventTransport implements EventTransport
{
    private readonly ClientInterface $httpClient;
    private readonly RequestFactoryInterface $requestFactory;
    private readonly StreamFactoryInterface $streamFactory;
    private readonly LoggerInterface $logger;

    /** @var list<TrackableEvent> */
    private array $queue = [];

    /**
     * Auth kill-switch (S8): set on an HTTP 401. Once disabled, the transport
     * stops buffering and sending for the rest of the process lifetime rather
     * than spinning on a credential that will never succeed.
     */
    private bool $disabled = false;

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $apiKey,
        private readonly int $batchSize = 10,
        ?ClientInterface $httpClient = null,
        ?RequestFactoryInterface $requestFactory = null,
        ?StreamFactoryInterface $streamFactory = null,
        ?LoggerInterface $logger = null,
        /** Event-delivery request timeout (ms), applied to auto-discovered Guzzle clients. */
        private readonly int $timeoutMs = 10_000,
    ) {
        $this->httpClient = HttpClientFactory::resolve($httpClient, $this->timeoutMs);
        $this->requestFactory = $requestFactory ?? Psr17FactoryDiscovery::findRequestFactory();
        $this->streamFactory = $streamFactory ?? Psr17FactoryDiscovery::findStreamFactory();
        $this->logger = $logger ?? new NullLogger();
    }

    public function log(TrackableEvent $event): void
    {
        if ($this->disabled) {
            return;
        }

        $this->queue[] = $event;

        if (count($this->queue) >= $this->batchSize) {
            $this->flush();
        }
    }

    public function flush(): void
    {
        if ($this->disabled || count($this->queue) === 0) {
            return;
        }

        $events = $this->queue;
        $this->queue = [];

        try {
            $request = $this->requestFactory
                ->createRequest('POST', rtrim($this->baseUrl, '/') . '/v1/events/batch')
                ->withHeader('Content-Type', 'application/json')
                ->withHeader('Authorization', 'Bearer ' . $this->apiKey)
                ->withBody($this->streamFactory->createStream($this->encodeBatch($events)));

            $response = $this->httpClient->sendRequest($request);
            $status = $response->getStatusCode();
            if ($status === 401) {
                // Auth kill-switch (S8): a bad credential will never succeed —
                // stop delivery for the rest of the process, dropping the batch.
                $this->disabled = true;
                $this->queue = [];
                $this->logger->warning('[Traffical] Event delivery disabled after HTTP 401 (bad API key)');
            } elseif ($status < 200 || $status >= 300) {
                $this->logger->warning('[Traffical] Event batch returned non-2xx', ['status' => $status]);
            }
        } catch (\Throwable $e) {
            // Fire-and-forget: log and drop. The host request must not fail
            // because analytics delivery failed. An API key with a line break
            // ends up here too: the PSR-7 library refuses it as a header.
            $this->logger->warning('[Traffical] Event batch delivery failed', [
                'error' => ApiKeyRedactor::message($e, $this->apiKey),
            ]);
        }
    }

    public function pendingCount(): int
    {
        return count($this->queue);
    }

    /**
     * Encodes the events one by one, so that a value without a JSON form (S11)
     * only affects the event it is in.
     *
     * @param list<TrackableEvent> $events
     */
    private function encodeBatch(array $events): string
    {
        $encoded = array_map(fn (TrackableEvent $e): string => Json::encode($e->toArray(), $this->logger), $events);

        return '{"events":[' . implode(',', $encoded) . ']}';
    }
}
