<?php

declare(strict_types=1);

namespace Traffical\Support;

/**
 * Keeps the API key out of the log.
 *
 * HTTP libraries refuse a header with a line break, and some repeat its value
 * in the message. A key that was read from a file often ends with one.
 *
 * @internal
 */
final class ApiKeyRedactor
{
    /**
     * Returns the message of the error without the API key.
     */
    public static function message(\Throwable $error, string $apiKey): string
    {
        // The library may have trimmed the value before it refused it.
        return str_replace(trim($apiKey), '[API key]', $error->getMessage());
    }
}
