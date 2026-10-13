<?php

use App\Jobs\SweepRestoreTreesJob;
use App\Models\Server;
use App\Models\User;
use App\Services\Restore\RestoreTreeSweeper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

/**
 * A failing server is logged and skipped, never rethrown — one unreachable host
 * must not strand the rest of the user's trees (the cron loop's per-server
 * catch, 17m). Restoring `throw $e` in processUser() makes both tests below
 * fail: handle() would propagate before the second server is ever swept.
 */
it('keeps sweeping the remaining servers after one server throws', function (): void {
    $user = User::factory()->create();
    $first = Server::factory()->create(['user_id' => $user->id]);
    $second = Server::factory()->create(['user_id' => $user->id]);

    $secondSweepResult = null;

    $sweeper = Mockery::mock(RestoreTreeSweeper::class);
    $sweeper->shouldReceive('sweep')
        ->once()
        ->with(Mockery::on(fn (Server $s): bool => $s->id === $first->id))
        ->andThrow(new RuntimeException('ssh: connection refused'));
    $sweeper->shouldReceive('sweep')
        ->once()
        ->with(Mockery::on(fn (Server $s): bool => $s->id === $second->id))
        ->andReturnUsing(function () use (&$secondSweepResult) {
            return $secondSweepResult = [];
        });

    // No exception escapes handle() — the throw is swallowed after logging.
    (new SweepRestoreTreesJob($user->id))->handle($sweeper);

    expect($secondSweepResult)->toBe([]);
});

it('logs the failing server and still emits the completed summary', function (): void {
    $user = User::factory()->create();
    $first = Server::factory()->create(['user_id' => $user->id]);
    $second = Server::factory()->create(['user_id' => $user->id]);

    $secondSweepResult = null;

    $sweeper = Mockery::mock(RestoreTreeSweeper::class);
    $sweeper->shouldReceive('sweep')
        ->once()
        ->with(Mockery::on(fn (Server $s): bool => $s->id === $first->id))
        ->andThrow(new RuntimeException('ssh: connection refused'));
    $sweeper->shouldReceive('sweep')
        ->once()
        ->with(Mockery::on(fn (Server $s): bool => $s->id === $second->id))
        ->andReturnUsing(function () use (&$secondSweepResult, $second) {
            return $secondSweepResult = ['/var/tmp/stratum/restores/'.$second->id.'/old-tree'];
        });

    Log::shouldReceive('error')
        ->once()
        ->with('SweepRestoreTreesJob: sweep failed', Mockery::on(fn (array $ctx): bool => $ctx['server_id'] === $first->id
            && str_contains((string) $ctx['error'], 'connection refused')));
    Log::shouldReceive('info')
        ->once()
        ->with('SweepRestoreTreesJob: removed expired restore trees', Mockery::on(fn (array $ctx): bool => $ctx['server_id'] === $second->id
            && $ctx['removed_paths'] === ['/var/tmp/stratum/restores/'.$second->id.'/old-tree']));
    Log::shouldReceive('info')
        ->once()
        ->with('SweepRestoreTreesJob: completed', Mockery::on(fn (array $ctx): bool => $ctx['user_id'] === $user->id
            && $ctx['total_servers'] === 2
            && $ctx['total_trees_removed'] === 1));

    (new SweepRestoreTreesJob($user->id))->handle($sweeper);

    expect($secondSweepResult)->toBe(['/var/tmp/stratum/restores/'.$second->id.'/old-tree']);
});
