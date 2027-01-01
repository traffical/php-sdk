<?php

declare(strict_types=1);

namespace Traffical\Tests\Support;

use ErrorException;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;

/**
 * Turns PHP warnings and notices into exceptions, as the error handlers of
 * Laravel and Symfony do. In such a host a warning inside the SDK is an
 * uncaught exception, so host-safety tests run under these rules.
 */
trait WarningsAsExceptions
{
    #[Before]
    protected function throwOnWarnings(): void
    {
        set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
            if ((error_reporting() & $level) === 0) {
                return false;
            }

            throw new ErrorException($message, 0, $level, $file, $line);
        });
    }

    #[After]
    protected function restoreErrorHandler(): void
    {
        restore_error_handler();
    }
}
