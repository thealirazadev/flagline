<?php

declare(strict_types=1);

namespace Flagline;

/** The reasons passed to the on_error callback. */
final class ErrorReason
{
    /** The request failed before a response arrived (DNS, connect, timeout, TLS). */
    public const NETWORK = 'network';

    /** The server answered with something other than 200 or 304. */
    public const HTTP_STATUS = 'http_status';

    /** The body does not match X-Flagline-Signature: tampered, or the wrong signing secret. */
    public const SIGNATURE_MISMATCH = 'signature_mismatch';

    /** The document is signed but its schema_version (or shape) is not one this SDK understands. */
    public const SCHEMA_VERSION = 'schema_version';

    private function __construct() {}
}
