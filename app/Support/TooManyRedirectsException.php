<?php

namespace App\Support;

use RuntimeException;

/**
 * Thrown when a fetch keeps redirecting past the allowed number of hops.
 * Unlike BlockedUrlException this is not a security refusal: the site is just misbehaving.
 */
class TooManyRedirectsException extends RuntimeException {}
