<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Models\Server;
use App\Services\Verification\VerificationLogCapture;
use Illuminate\Support\Facades\Config;

class VerificationLogCaptureRecordingExecutor implements ServerExecutor
{
    /** @var array<int, array{server: Server, command: string, timeout: ?int, result: CommandResult}> */
    public array $executed = [];

    /** @var list<CommandResult> */
    public array $responses = [];

    public function execute(Server $server, string $command, ?int $timeoutSeconds = null): CommandResult
    {
        $response = array_shift($this->responses) ?? new CommandResult(0, '', '');

        $this->executed[] = [
            'server' => $server,
            'command' => $command,
            'timeout' => $timeoutSeconds,
            'result' => $response,
        ];

        return $response;
    }

    public function disconnect(Server $server): void {}
}

function logCaptureServer(string $id = '1'): Server
{
    return Server::factory()->make(['id' => $id]);
}

function makeLogCapture(array $responses = []): array
{
    $executor = new VerificationLogCaptureRecordingExecutor;
    $executor->responses = $responses;

    $capture = new VerificationLogCapture($executor);

    return [$executor, $capture];
}

beforeEach(function (): void {
    Config::set('verification.log_capture_tail_bytes', 16 * 1024);
});

afterEach(function (): void {
    Mockery::close();
});

describe('VerificationLogCapture::captureContainer()', function (): void {
    it('runs docker logs --tail 200 <container> 2>&1 and returns the capped tail', function (): void {
        $server = logCaptureServer();
        $output = str_repeat("line\n", 500); // ~2500 bytes
        [$executor, $capture] = makeLogCapture([
            new CommandResult(0, $output, ''),
        ]);

        $result = $capture->captureContainer($server, 'my-container');

        expect($result)->toBeString()
            ->and(strlen($result))->toBeLessThanOrEqual(16 * 1024)
            ->and($executor->executed)->toHaveCount(1)
            ->and($executor->executed[0]['command'])->toBe("docker logs --tail 200 'my-container' 2>&1");
    });

    it('redacts values matching PASSWORD|SECRET|TOKEN|KEY|DATABASE_URL (case-insensitive)', function (): void {
        $server = logCaptureServer();
        $output = "PASSWORD=secret123\nSECRET_TOKEN=abcdef\nDATABASE_URL=postgres://user:pass@host/db\nNORMAL=value\n";
        [$executor, $capture] = makeLogCapture([
            new CommandResult(0, $output, ''),
        ]);

        $result = $capture->captureContainer($server, 'my-container');

        expect($result)->not->toContain('secret123')
            ->and($result)->not->toContain('abcdef')
            ->and($result)->not->toContain('pass@host')
            ->and($result)->toContain('NORMAL=value');
    });

    it('redacts URL userinfo (user:pass@host)', function (): void {
        $server = logCaptureServer();
        $output = "connecting to postgres://admin:password123@db.example.com:5432/mydb\n";
        [$executor, $capture] = makeLogCapture([
            new CommandResult(0, $output, ''),
        ]);

        $result = $capture->captureContainer($server, 'my-container');

        expect($result)->not->toContain('password123')
            ->and($result)->not->toContain('admin:')
            ->and($result)->toContain('postgres://***:***@db.example.com');
    });

    it('returns empty string on executor failure (non-zero exit)', function (): void {
        $server = logCaptureServer();
        [$executor, $capture] = makeLogCapture([
            new CommandResult(1, '', 'container not found'),
        ]);

        $result = $capture->captureContainer($server, 'my-container');

        expect($result)->toBe('');
    });

    it('returns empty string on executor exception', function (): void {
        $server = logCaptureServer();
        [$executor, $capture] = makeLogCapture([]);

        // Simulate exception by providing a response that throws
        // We'll use a mock that throws instead
        $mockExecutor = Mockery::mock(ServerExecutor::class);
        $mockExecutor->shouldReceive('execute')
            ->andThrow(new RuntimeException('SSH connection failed'));
        $mockExecutor->shouldReceive('disconnect')->with(Mockery::type(Server::class));

        $captureWithException = new VerificationLogCapture($mockExecutor);
        $result = $captureWithException->captureContainer($server, 'my-container');

        expect($result)->toBe('');
    });

    it('caps output at 16 KiB keeping the tail', function (): void {
        $server = logCaptureServer();
        // Generate output larger than 16 KiB
        $output = str_repeat('x', 20 * 1024);
        [$executor, $capture] = makeLogCapture([
            new CommandResult(0, $output, ''),
        ]);

        $result = $capture->captureContainer($server, 'my-container');

        expect(strlen($result))->toBeLessThanOrEqual(16 * 1024)
            ->and($result)->toStartWith('...');
    });
});

describe('VerificationLogCapture::captureService()', function (): void {
    it('runs docker compose logs --tail 200 <service> through ComposeCommandBuilder', function (): void {
        $server = logCaptureServer();
        $project = [
            'slug' => 'test-project',
            'deploy_path' => '/mnt/test',
            'compose_dir' => '/mnt/test/compose',
            'files' => [['destination' => '/mnt/test/compose/docker-compose.yml']],
            'env' => null,
            'volumes' => [],
            'databases' => [],
            'verification' => true,
        ];
        $output = "service log line 1\nservice log line 2\n";
        [$executor, $capture] = makeLogCapture([
            new CommandResult(0, $output, ''),
        ]);

        $result = $capture->captureService($server, $project, 'web');

        expect($result)->toBeString()
            ->and($executor->executed)->toHaveCount(1)
            ->and($executor->executed[0]['command'])->toContain('docker compose')
            ->and($executor->executed[0]['command'])->toContain("logs --tail 200 'web'");
    });

    it('applies the same redaction as captureContainer', function (): void {
        $server = logCaptureServer();
        $project = [
            'slug' => 'test-project',
            'deploy_path' => '/mnt/test',
            'compose_dir' => '/mnt/test/compose',
            'files' => [['destination' => '/mnt/test/compose/docker-compose.yml']],
            'env' => null,
            'volumes' => [],
            'databases' => [],
            'verification' => true,
        ];
        $output = "DATABASE_URL=postgres://user:secret@db:5432/app\n";
        [$executor, $capture] = makeLogCapture([
            new CommandResult(0, $output, ''),
        ]);

        $result = $capture->captureService($server, $project, 'web');

        expect($result)->not->toContain('secret')
            ->and($result)->toContain('postgres://***:***@db:5432/app');
    });

    it('returns empty string on executor failure', function (): void {
        $server = logCaptureServer();
        $project = [
            'slug' => 'test-project',
            'deploy_path' => '/mnt/test',
            'compose_dir' => '/mnt/test/compose',
            'files' => [['destination' => '/mnt/test/compose/docker-compose.yml']],
            'env' => null,
            'volumes' => [],
            'databases' => [],
            'verification' => true,
        ];
        [$executor, $capture] = makeLogCapture([
            new CommandResult(1, '', 'service not found'),
        ]);

        $result = $capture->captureService($server, $project, 'web');

        expect($result)->toBe('');
    });
});
