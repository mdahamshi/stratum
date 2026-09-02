<?php

return [

    /*
    |--------------------------------------------------------------------------
    | SSH Transport
    |--------------------------------------------------------------------------
    |
    | Connection settings for the SSH transport used by SshServerExecutor.
    |
    */

    /*
    | Timeout (seconds) applied to both SSH connection establishment and each
    | remote command's execution. phpseclib seeds its read timeout from this
    | single value for the initial connection handshake and, per exec, for the
    | command — one knob covers both.
    */
    'timeout' => (int) env('SSH_TIMEOUT', 30),

];
