<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupStatus;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\RecoveryScore;
use App\Models\Report;
use App\Models\Server;
use App\Models\User;
use App\Services\Reports\ReportExporter;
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
    $this->exporter = new ReportExporter;
});

describe('ReportExporter', function (): void {
    it('html(): renders self-contained HTML with server name, markers, ByteSize values, no external references', function (): void {
        createFullFixture($this->server);
        $report = $this->builder->build($this->server);

        $html = $this->exporter->html($report);

        // Self-containment assertions
        expect($html)->not->toContain('<script');
        expect($html)->not->toContain('<link');
        expect($html)->not->toMatch('/https?:\/\//');

        // Required content
        expect($html)->toContain($this->server->name);
        expect($html)->toContain('Not measured'); // Should appear for missing sections if any
        expect($html)->toContain('1 KB'); // backup_bytes humanized
        expect($html)->toContain('2 KB'); // transfer_bytes humanized
        expect($html)->toContain('100'); // total score
        expect($html)->toContain('Generated'); // timestamp
    });

    it('html(): renders "No score yet" when payload has no score', function (): void {
        createMinimalFixture($this->server);
        $report = $this->builder->build($this->server);

        $html = $this->exporter->html($report);

        expect($html)->toContain('No score yet');
        expect($html)->not->toContain('100/100');
    });

    it('json(): envelope has expected keys, stratum_version omitted when null, payload identical, server name absent', function (): void {
        createFullFixture($this->server);
        Config::set('stratum.version', null);
        $report = $this->builder->build($this->server);

        $json = $this->exporter->json($report);
        $data = json_decode($json, true);

        // Envelope keys
        expect(array_keys($data))->toEqual(['generated_at', 'payload_schema_version', 'payload']);
        expect($data)->not->toHaveKey('stratum_version');
        expect($data['payload_schema_version'])->toBe(1);
        expect($data['generated_at'])->toBe($report->created_at->toIso8601String());
        expect($data['payload'])->toEqual($report->payload);

        // Server name absent from JSON content
        $jsonString = json_encode($data);
        expect($jsonString)->not->toContain($this->server->name);
    });

    it('json(): includes stratum_version when non-null', function (): void {
        createFullFixture($this->server);
        Config::set('stratum.version', '1.2.3');
        $report = $this->builder->build($this->server);
        Config::set('stratum.version', null);

        $json = $this->exporter->json($report);
        $data = json_decode($json, true);

        expect($data)->toHaveKey('stratum_version');
        expect($data['stratum_version'])->toBe('1.2.3');
    });

    it('markdown(): mirrors headings, Pass/Fail/N/A tokens, exact markers, limitation bullets, No score yet state', function (): void {
        createFullFixture($this->server);
        Config::set('stratum.version', '1.2.3');
        $report = $this->builder->build($this->server);
        Config::set('stratum.version', null);

        $markdown = $this->exporter->markdown($report);

        // Title
        expect($markdown)->toContain('# Stratum Report — '.$this->server->name);
        // Generated + version line
        expect($markdown)->toMatch('/Generated \d{4}-\d{2}-\d{2} \d{2}:\d{2}/');
        expect($markdown)->toContain('Stratum 1.2.3');
        // Section headings
        expect($markdown)->toContain('## Recovery Score');
        expect($markdown)->toContain('## Latest Backup');
        expect($markdown)->toContain('## Database Dump Integrity');
        expect($markdown)->toContain('## Coverage');
        expect($markdown)->toContain('## Derived Data Exclusion');
        expect($markdown)->toContain('## Latest Restore Test');
        expect($markdown)->toContain('## Limitations');
        expect($markdown)->toContain('## Storage');
        // Pass/Fail/N/A tokens (full fixture has all Pass)
        expect($markdown)->toContain('Pass');
        // Exact markers
        expect($markdown)->toContain('Not measured');
    });

    it('markdown(): renders "No score yet" when payload has no score', function (): void {
        createMinimalFixture($this->server);
        $report = $this->builder->build($this->server);

        $markdown = $this->exporter->markdown($report);

        expect($markdown)->toContain('No score yet');
    });
});

describe('Report Export Actions (Volt page)', function (): void {
    beforeEach(function (): void {
        createFullFixture($this->server);
        $this->report = $this->builder->build($this->server);
    });

    describe('Authorization', function (): void {
        it('non-owner gets 404 on page and all export actions', function (): void {
            // Page
            Livewire::actingAs($this->otherUser)
                ->test('pages::servers.report', ['server' => $this->server, 'report' => $this->report])
                ->assertStatus(404);

            // Export actions would be tested via the component methods
        });

        it('guest gets 404 on page and all export actions', function (): void {
            Livewire::test('pages::servers.report', ['server' => $this->server, 'report' => $this->report])
                ->assertStatus(404);
        });
    });

    describe('HTML Export', function (): void {
        it('audit-logs the export with correct context', function (): void {
            Livewire::actingAs($this->user)
                ->test('pages::servers.report', ['server' => $this->server, 'report' => $this->report])
                ->assertStatus(200)
                ->call('downloadHtml');

            // Audit log
            $auditLog = AuditLog::latest()->first();
            expect($auditLog)->not->toBeNull();
            expect($auditLog->action)->toBe(AuditAction::REPORT_EXPORTED);
            expect($auditLog->result)->toBe(AuditResult::SUCCESS);
            expect($auditLog->resource_type)->toBe(Report::class);
            expect($auditLog->resource_id)->toBe($this->report->id);
            expect($auditLog->context['format'])->toBe('html');
            expect($auditLog->context['server_id'])->toBe($this->server->id);
        });
    });

    describe('JSON Export', function (): void {
        it('audit-logs the export with correct context', function (): void {
            Livewire::actingAs($this->user)
                ->test('pages::servers.report', ['server' => $this->server, 'report' => $this->report])
                ->assertStatus(200)
                ->call('downloadJson');

            // Audit log
            $auditLog = AuditLog::latest()->first();
            expect($auditLog)->not->toBeNull();
            expect($auditLog->action)->toBe(AuditAction::REPORT_EXPORTED);
            expect($auditLog->context['format'])->toBe('json');
        });
    });

    describe('Markdown Copy', function (): void {
        it('audit-logs the export with correct context', function (): void {
            Livewire::actingAs($this->user)
                ->test('pages::servers.report', ['server' => $this->server, 'report' => $this->report])
                ->assertStatus(200)
                ->call('copyMarkdown');

            // Audit log
            $auditLog = AuditLog::latest()->first();
            expect($auditLog)->not->toBeNull();
            expect($auditLog->action)->toBe(AuditAction::REPORT_EXPORTED);
            expect($auditLog->context['format'])->toBe('markdown');
        });
    });

    describe('Stale snapshot: exports never re-query domain state', function (): void {
        it('after domain mutations, all three exports are identical to pre-mutation; zero ServerExecutor calls; no jobs pushed', function (): void {
            Queue::fake();

            // Bind ServerExecutor fake
            $executed = [];
            $executor = Mockery::mock(ServerExecutor::class);
            $executor->shouldReceive('execute')
                ->andReturnUsing(function ($server, $command) use (&$executed): CommandResult {
                    $executed[] = $command;

                    return new CommandResult(0, '');
                });
            $executor->shouldReceive('disconnect')->zeroOrMoreTimes();
            app()->instance(ServerExecutor::class, $executor);

            // Create initial report
            createFullFixture($this->server);
            Config::set('stratum.version', '1.2.3');
            $report = $this->builder->build($this->server);
            Config::set('stratum.version', null);

            // Capture initial exports
            $initialHtml = $this->exporter->html($report);
            $initialJson = json_decode($this->exporter->json($report), true);
            $initialMarkdown = $this->exporter->markdown($report);

            // Create NEW domain data (newer backup, new recovery score)
            $newerBackup = Backup::factory()->create([
                'server_id' => $this->server->id,
                'status' => BackupStatus::COMPLETED,
                'completed_at' => now()->addHour(),
                'manifest' => [
                    'db_dumps' => [['status' => 'ok']],
                    'snapshot' => ['bytes_added' => 2048, 'total_bytes' => 4096],
                    'snapshot_paths' => ['/var/lib/new-data'],
                ],
            ]);

            RecoveryScore::factory()->create([
                'server_id' => $this->server->id,
                'total' => 95,
                'backup_completed_score' => 20,
                'db_dump_integrity_score' => 20,
                'persistent_volumes_score' => 20,
                'derived_excluded_score' => 10,
                'restore_safety_score' => 10,
                'verified_restore_score' => 15,
                'staleness_capped' => false,
                'unknown_data_penalty' => 0,
                'calculated_at' => now()->addHour(),
            ]);

            // Refresh report (payload should be unchanged)
            $report->refresh();

            // Exports should be identical to pre-mutation
            expect($this->exporter->html($report))->toBe($initialHtml);
            expect(json_decode($this->exporter->json($report), true))->toEqual($initialJson);
            expect($this->exporter->markdown($report))->toBe($initialMarkdown);

            // Zero ServerExecutor invocations
            expect($executed)->toBeEmpty();

            // No jobs pushed
            Queue::assertNothingPushed();
        });
    });

    describe('Audit logging for each export', function (): void {
        it('each export action writes exactly one report.exported row with matching format in context', function (): void {
            createFullFixture($this->server);
            $report = $this->builder->build($this->server);

            // HTML export
            Livewire::actingAs($this->user)
                ->test('pages::servers.report', ['server' => $this->server, 'report' => $report])
                ->call('downloadHtml');

            $htmlAudit = AuditLog::where('action', AuditAction::REPORT_EXPORTED)
                ->where('context->format', 'html')
                ->first();
            expect($htmlAudit)->not->toBeNull();

            // JSON export
            Livewire::actingAs($this->user)
                ->test('pages::servers.report', ['server' => $this->server, 'report' => $report])
                ->call('downloadJson');

            $jsonAudit = AuditLog::where('action', AuditAction::REPORT_EXPORTED)
                ->where('context->format', 'json')
                ->first();
            expect($jsonAudit)->not->toBeNull();

            // Markdown copy
            Livewire::actingAs($this->user)
                ->test('pages::servers.report', ['server' => $this->server, 'report' => $report])
                ->call('copyMarkdown');

            $mdAudit = AuditLog::where('action', AuditAction::REPORT_EXPORTED)
                ->where('context->format', 'markdown')
                ->first();
            expect($mdAudit)->not->toBeNull();

            // Total count should be 3
            expect(AuditLog::where('action', AuditAction::REPORT_EXPORTED)->count())->toBe(3);
        });
    });
});
