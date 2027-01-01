<?php

declare(strict_types=1);

namespace Traffical\Support;

use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

/**
 * Passes messages on to the application's logger and contains its failures.
 *
 * The SDK logs exactly when something else went wrong. A logger that throws
 * then, for example because its file is not writable, would turn a contained
 * error into an uncaught exception (S11).
 *
 * @internal
 */
final class SafeLogger extends AbstractLogger
{
    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    /**
     * @param mixed $level
     * @param array<mixed> $context
     */
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        try {
            $this->logger->log($level, $message, $context);
        } catch (\Throwable) {
            // Nowhere left to report it.
        }
    }
}
