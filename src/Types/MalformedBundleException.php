<?php

declare(strict_types=1);

namespace Traffical\Types;

use RuntimeException;

/**
 * Thrown when a config bundle is structurally unusable (S8, S11) — e.g.
 * `bucketCount < 1`, or a missing/empty `hashing.unitKey`. See
 * {@see BundleValidator} for the rules.
 *
 * A malformed bundle MUST be discarded rather than replace a good cached bundle:
 * the config sources and {@see \Traffical\Client::getBundle()} catch this and
 * fail open (keep last-good → localConfig → caller defaults), so the SDK never
 * crashes out of decide()/getParams() on a bad payload.
 */
final class MalformedBundleException extends RuntimeException
{
}
