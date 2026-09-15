<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * SSH host key verification failed — the remote host presented a different
 * key than the one stored on first connect (TOFU).
 */
class HostKeyMismatchException extends RuntimeException {}
