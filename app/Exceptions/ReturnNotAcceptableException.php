<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A return transfer can't be accepted. The message is written for the user.
 */
class ReturnNotAcceptableException extends RuntimeException {}
