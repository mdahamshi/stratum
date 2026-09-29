<?php

namespace App\Support;

use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Throwable;

/**
 * Can the backup queue accept a job right now?
 *
 * The manual-trigger path writes its QUEUED row BEFORE it dispatches (GF-25c),
 * so a dispatch that dies on an unreachable redis leaves a row that nothing
 * will ever pick up — and the one-in-flight guard (QUEUED+RUNNING) then blocks
 * that server/destination pair for good. This is the pre-flight check for
 * exactly that ordering, asked once per attempt, before the row exists.
 *
 * Interface: `online(): bool` is total — it never throws, whatever redis does,
 * and reports only whether the queue backend answered. The connection name is
 * supplied by the container from the `redis-long` queue connection's own
 * config, so a long queue pointed at a different redis moves the probe with it.
 *
 * Known limit, stated rather than hidden: a PING proves the backend is
 * reachable, not that a Horizon worker is consuming. A live redis with a dead
 * worker still reads as online. Anything stronger means moving data through
 * the queue, which is not a probe.
 */
class BackupQueueHealth
{
    public function __construct(
        private readonly RedisFactory $redis,
        private readonly string $connection,
    ) {}

    /**
     * One PING round trip against the configured redis connection.
     *
     * PING is the cheapest command that still forces a real connect plus
     * authentication handshake, so every failure that would also break the
     * dispatch — server down, wrong host/port, bad password, unreachable
     * network, a misconfigured connection name — surfaces here instead. It
     * moves no data and cannot be satisfied by a lazy client object that has
     * never opened a socket.
     *
     * Uses `command('ping')` rather than `->ping()`: identical wire cost, but
     * `ping()` only exists on Connection through its `@mixin \Redis` __call
     * forward, while `command()` is a real, checked method (and still fires
     * Laravel's CommandExecuted/CommandFailed events).
     */
    public function online(): bool
    {
        try {
            $this->redis->connection($this->connection)->command('ping');
        } catch (Throwable) {
            return false;
        }

        return true;
    }
}
