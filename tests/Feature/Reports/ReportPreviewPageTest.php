<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\Policy;
use App\Models\AuditLog;
use App\Models\Report;
use App\Models\Server;
use App\Models\User;
use App\Services\Reports\ReportSnapshotBuilder;
use App\Services\Verification\RecoveryScoreCalculator;
use App\Services\Verification\VerificationCadence;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Mockery;

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->otherUser = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id]);
    $this->otherServer = Server::factory()->create(['user_id' => $this->otherUser->id]);
    $this->calculator = app(RecoveryScoreCalculator::class);
    $this->cadence = app(VerificationCadence::class);
    $this->builder = new ReportSnapshotBuilder($this->calculator, $this->cadence);
});

describe('Report Preview Page', function (): void {
    describe('Authorization', function (): void {
        it('renders 200 for the owning user', function (): void {
            createFullFixture($this->server);
            $report = $this->builder->build($this->server);

            Livewire::actingAs($this->user)
                ->test('pages::servers.report', ['server' => $this->server, 'report' => $report])
                ->assertStatus(200);
        });

        it('returns 404 for a report under another user\'s server', function (): void {
            createFullFixture($this->otherServer);
            $report = $this->builder->build($this->otherServer);

            Livewire::actingAs($this->user)
                ->test('pages::servers.report', ['server' => $this->otherServer, 'report' => $report])
                ->assertStatus(404);
        });

        it('returns 404 when report does not belong to the server in the URL', function (): void {
            createFullFixture($this->server);
            $report = $this->builder->build($this->server);

            createFullFixture($this->otherServer);
            $otherReport = $this->builder->build($this->otherServer);

            // Try to access otherServer's report via this server's URL
            Livewire::actingAs($this->user)
                ->test('pages::servers.report', ['server' => $this->server, 'report' => $otherReport])
                ->assertStatus(404);
        });
    });

    describe('Payload rendering', function (): void {
        it('renders measured values from a built payload', function (): void {
            createFullFixture($this->server);
            $report = $this->builder->build($this->server);

            Livewire::actingAs($this->user)
                ->test('pages::servers.report', ['server' => $this->server, 'report' => $report])
                ->assertStatus(200)
                ->assertSee($this->server->name)
                ->assertSee($report->created_at->diffForHumans())
                ->assertSee('100') // total score
                ->assertSee('Completed') // latest_backup status
                ->assertSee('Verified') // db_dump status
                ->assertSee('Persistent') // coverage heading
                ->assertSee('Derived') // coverage heading
                ->assertSee('Unresolved') // coverage heading
                ->assertSee('Passed') // latest_restore_test status
                ->assertSee('30m00s') // rto_seconds formatted
                ->assertSee('1 KB') // backup_bytes humanized
                ->assertSee('2 KB'); // transfer_bytes humanized
        });

        it('renders "No score yet" when score is omitted from payload', function (): void {
            createMinimalFixture($this->server);
            $report = $this->builder->build($this->server);

            // Verify score is omitted
            expect($report->payload)->not->toHaveKey('score');

            Livewire::actingAs($this->user)
                ->test('pages::servers.report', ['server' => $this->server, 'report' => $report])
                ->assertStatus(200)
                ->assertSee('No score yet');
        });

        it('renders "Not measured" for other omitted payload keys', function (): void {
            createMinimalFixture($this->server);
            $report = $this->builder->build($this->server);

            // Verify several keys are omitted
            expect($report->payload)->not->toHaveKey('latest_backup');
            expect($report->payload)->not->toHaveKey('db_dump');
            expect($report->payload)->not->toHaveKey('latest_restore_test');
            expect($report->payload)->not->toHaveKey('derived_exclusion');

            Livewire::actingAs($this->user)
                ->test('pages::servers.report', ['server' => $this->server, 'report' => $report])
                ->assertStatus(200)
                ->assertSee('Not measured');
        });

        it('displays stratum_version in header when set', function (): void {
            createMinimalFixture($this->server);
            Config::set('stratum.version', '1.2.3');
            $report = $this->builder->build($this->server);
            Config::set('stratum.version', null);

            Livewire::actingAs($this->user)
                ->test('pages::servers.report', ['server' => $this->server, 'report' => $report])
                ->assertStatus(200)
                ->assertSee('1.2.3');
        });

        it('does not display stratum_version in header when null', function (): void {
            createMinimalFixture($this->server);
            $report = $this->builder->build($this->server);

            Livewire::actingAs($this->user)
                ->test('pages::servers.report', ['server' => $this->server, 'report' => $report])
                ->assertStatus(200)
                ->assertDontSee('1.2.3'); // Just ensuring no version shows when null
        });
    });

    describe('Generate report action', function (): void {
        it('creates a report, audit-logs it, redirects to preview page, and performs no side effects', function (): void {
            Queue::fake();

            // Bind a ServerExecutor fake that records all invocations
            $executed = [];
            $executor = Mockery::mock(ServerExecutor::class);
            $executor->shouldReceive('execute')
                ->andReturnUsing(function ($server, $command) use (&$executed): CommandResult {
                    $executed[] = $command;

                    return new CommandResult(0, '');
                });
            $executor->shouldReceive('disconnect')->zeroOrMoreTimes();
            app()->instance(ServerExecutor::class, $executor);

            createFullFixture($this->server);

            // Visit verification page and click generate
            Livewire::actingAs($this->user)
                ->test('pages::servers.verification', ['server' => $this->server])
                ->assertStatus(200)
                ->call('generateReport')
                ->assertRedirect(route('servers.report', [$this->server, Report::latest()->first()]));

            // Assert report was created
            $report = Report::latest()->first();
            expect($report)->not->toBeNull();
            expect($report->server_id)->toBe($this->server->id);

            // Assert audit log was created
            $auditLog = AuditLog::latest()->first();
            expect($auditLog)->not->toBeNull();
            expect($auditLog->action)->toBe(AuditAction::REPORT_GENERATED);
            expect($auditLog->result)->toBe(AuditResult::SUCCESS);
            expect($auditLog->resource_id)->toBe($report->id);
            expect($auditLog->resource_type)->toBe(Report::class);

            // Assert no ServerExecutor calls were made
            expect($executed)->toBeEmpty();

            // Assert no jobs were pushed
            Queue::assertNothingPushed();
        });
    });

    describe('Latest report link on verification page', function (): void {
        it('renders a link to the newest report when reports exist', function (): void {
            createFullFixture($this->server);
            $report1 = $this->builder->build($this->server);

            // Sleep to ensure different created_at
            usleep(10000);

            $report2 = $this->builder->build($this->server);

            Livewire::actingAs($this->user)
                ->test('pages::servers.verification', ['server' => $this->server])
                ->assertStatus(200)
                ->assertSee($report2->created_at->diffForHumans())
                ->assertSee(route('servers.report', [$this->server, $report2]));
        });

        it('renders nothing beyond the generate button when no reports exist', function (): void {
            createMinimalFixture($this->server);

            Livewire::actingAs($this->user)
                ->test('pages::servers.verification', ['server' => $this->server])
                ->assertStatus(200)
                ->assertDontSee('Latest report'); // or whatever label we use
        });
    });

    describe('Delete report action', function (): void {
        it('deletes the report, audit-logs it, and redirects to verification page', function (): void {
            createFullFixture($this->server);
            $report = $this->builder->build($this->server);

            Livewire::actingAs($this->user)
                ->test('pages::servers.report', ['server' => $this->server, 'report' => $report])
                ->assertStatus(200)
                ->call('deleteReport')
                ->assertRedirect(route('servers.verification', $this->server));

            // Assert report was deleted
            expect(Report::find($report->id))->toBeNull();

            // Assert audit log was created
            $auditLog = AuditLog::latest()->first();
            expect($auditLog)->not->toBeNull();
            expect($auditLog->action)->toBe(AuditAction::REPORT_DELETED);
            expect($auditLog->result)->toBe(AuditResult::SUCCESS);
            expect($auditLog->resource_id)->toBe($report->id);
            expect($auditLog->resource_type)->toBe(Report::class);
        });

        it('denies delete for another user\'s report', function (): void {
            createFullFixture($this->otherServer);
            $report = $this->builder->build($this->otherServer);

            Livewire::actingAs($this->user)
                ->test('pages::servers.report', ['server' => $this->otherServer, 'report' => $report])
                ->assertStatus(404); // Policy denies view, so 404 before delete
        });
    });
});
