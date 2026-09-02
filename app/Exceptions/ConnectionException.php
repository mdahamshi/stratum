<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * SSH connection could not be established (host unreachable, connection refused, etc.).
 */
class ConnectionException extends RuntimeException {}
