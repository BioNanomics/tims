<?php

namespace App\Support;

use RuntimeException;

/**
 * Thrown when a URL the server was asked to fetch is refused by OutboundUrlGuard
 * (wrong scheme, unresolvable host, or a host that resolves to a non-public address).
 */
class BlockedUrlException extends RuntimeException {}
