<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * SSH authentication failed (invalid key, wrong username, etc.).
 */
class AuthenticationException extends RuntimeException {}
