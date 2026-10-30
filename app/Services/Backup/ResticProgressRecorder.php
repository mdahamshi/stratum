<?php

namespace App\Services\Backup;

use App\Contracts\ServerExecutor;
use App\Models\Server;
use Closure;

class ResticProgressRecorder
{
    public function __construct(
        protected ?ServerExecutor $executor = null,
    ) {}

    public function capture(Server $server, string $containerName, Closure $persist): void
    {
        try {
            $executor = $this->executor ?? app(ServerExecutor::class);

            $result = $executor->execute($server, "docker logs --tail 20 {$containerName} 2>&1");

            $status = ResticJsonParser::parseLatestStatus($result->stdout);

            if ($status !== null) {
                $persist($status);
            }
        } catch (\Throwable) {
            // Progress capture must never fail the run.
        }
    }
}
