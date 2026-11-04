<?php

namespace Tests\Unit\Backup;

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Models\Server;
use App\Services\Backup\ResticProgressRecorder;
use Mockery;
use Tests\TestCase;

class ResticProgressRecorderTest extends TestCase
{
    public function test_captures_progress_from_docker_logs_tail_command(): void
    {
        $server = Mockery::mock(Server::class);
        $executor = Mockery::mock(ServerExecutor::class);

        $executor->shouldReceive('execute')
            ->once()
            ->with($server, 'docker logs --tail 20 container 2>&1')
            ->andReturn(new CommandResult(0, '{"message_type":"status","percent_done":0.42,"bytes_done":512,"total_bytes":1024,"files_done":5,"total_files":10}'));

        $persisted = null;
        $recorder = new ResticProgressRecorder($executor);

        $recorder->capture($server, 'container', function (array $status) use (&$persisted): void {
            $persisted = $status;
        });

        $this->assertNotNull($persisted);
        $this->assertSame(0.42, $persisted['percent_done']);
    }

    public function test_does_not_throw_on_executor_failure(): void
    {
        $server = Mockery::mock(Server::class);
        $executor = Mockery::mock(ServerExecutor::class);

        $executor->shouldReceive('execute')
            ->once()
            ->andThrow(new \RuntimeException('boom'));

        $recorder = new ResticProgressRecorder($executor);

        $persisted = false;
        $recorder->capture($server, 'container', function () use (&$persisted): void {
            $persisted = true;
            $this->fail('persist should not be called');
        });

        expect($persisted)->toBeFalse();
    }
}
