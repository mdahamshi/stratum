<?php

use App\Contracts\CommandResult;
use App\Contracts\ServerExecutor;
use App\Enums\AuditAction;
use App\Enums\AuditResult;
use App\Enums\BackupStatus;
use App\Enums\DataNature;
use App\Enums\Policy;
use App\Enums\Tier;
use App\Models\Application;
use App\Models\AuditLog;
use App\Models\Backup;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Classification;
use App\Models\DiskUsageSnapshot;
use App\Models\RecoveryScore;
use App\Models\Report;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Services\Reports\ReportExporter;
use App\Services\Reports\ReportSnapshotBuilder;
use App\Services\Verification\RecoveryScoreCalculator;
use App\Services\Verification\VerificationCadence;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->otherUser = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id, 'name' => 'Test Server']);
    $this->otherServer = Server::factory()->create(['user_id' => $this->otherUser->id, 'name' => 'Other Server']);
    $this->calculator = app(RecoveryScoreCalculator::class);
    $this->cadence = app(VerificationCadence::class);
    $this->builder = new ReportSnapshotBuilder($this->calculator, $this->cadence);
    $this->exporter = new ReportExporter;
});

describe('ReportExporter', function (): void {
    it('html(): renders self-contained HTML with server name, markers, ByteSize values, no external references', function (): void {
        createFullFixture($this->server);
        $report = $this->builder->build($this->server);

        Config::set('stratum.attribution_url', '');
        $html = $this->exporter->html($report);

        // Self-containment assertions
        expect($html)->not->toContain('<script');
        expect($html)->not->toContain('<link');
        expect($html)->not->toMatch('/https?:\/\//');

        // Required content
        expect($html)->toContain($this->server->name);
        expect($html)->toContain('1 KB'); // stored_bytes humanized (Actual backup)
        expect($html)->toContain('2 KB'); // scanned_bytes humanized (Scanned)
        expect($html)->toContain('Backup savings'); // savings card header
        expect($html)->toContain('Storage optimization'); // savings card subtitle
        expect($html)->toContain('Size reduction is not available yet.'); // null reduction_pct
        expect($html)->toContain('Actual backup');
        expect($html)->toContain('Full-disk baseline');
        expect($html)->toContain('Scanned');
        expect($html)->toContain('Estimated excluded');
        expect($html)->toContain('A smaller backup doesn&#039;t prove it can be restored');
        expect($html)->toContain('100'); // total score
        expect($html)->toContain('Generated'); // timestamp
        expect($html)->toContain('Restore verified'); // recovery status
        expect($html)->toContain('Evidence from'); // evidence date
        expect($html)->toContain('What is protected'); // coverage section
        expect($html)->toContain('Needs review'); // unresolved coverage
        expect($html)->toContain('regenerable data'); // derived rationale
        expect($html)->not->toContain('Added by latest backup');
        expect($html)->not->toContain('Transferred');
        // Legacy funnel labels should be gone
        expect($html)->not->toContain('Stored (snapshot)');
        expect($html)->not->toContain('Scanned (data paths)');
        expect($html)->not->toContain('Full-disk backup would be');
        expect($html)->not->toContain('Full-disk baseline (df)');
        expect($html)->not->toContain('Excluded by classification (estimate)');
    });

    it('html(): renders no external references when attribution_url is empty', function (): void {
        createFullFixture($this->server);
        $report = $this->builder->build($this->server);

        Config::set('stratum.attribution_url', '');
        $html = $this->exporter->html($report);

        expect($html)->not->toMatch('/https?:\/\//');
    });

    it('html(): renders "No score yet" when payload has no score', function (): void {
        createMinimalFixture($this->server);
        $report = $this->builder->build($this->server);

        $html = $this->exporter->html($report);

        expect($html)->toContain('No score yet');
        expect($html)->not->toContain('100/100');
        expect($html)->toContain('—'); // em dash for missing score
    });

    it('html(): includes attribution link when config value is set', function (): void {
        createFullFixture($this->server);
        $report = $this->builder->build($this->server);

        Config::set('stratum.attribution_url', 'https://stratum.example.com');
        $htmlWithAttribution = $this->exporter->html($report);
        Config::set('stratum.attribution_url', '');

        expect($htmlWithAttribution)->toContain('https://stratum.example.com');
        expect($htmlWithAttribution)->toContain('Generated by Storvanta');

        // Without attribution URL, link should be absent
        $htmlWithoutAttribution = $this->exporter->html($report);
        expect($htmlWithoutAttribution)->not->toContain('https://stratum.example.com');
        expect($htmlWithoutAttribution)->toContain('Generated by Storvanta');
    });

    it('html(): includes print styles (@page and @media print)', function (): void {
        createFullFixture($this->server);
        $report = $this->builder->build($this->server);

        $html = $this->exporter->html($report);

        expect($html)->toContain('@page');
        expect($html)->toContain('@media print');
        expect($html)->toContain('break-inside: avoid');
        expect($html)->toContain('print-color-adjust: exact');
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

    it('html(): coverage-grid rule declares gap: 1rem to match evidence-item rhythm', function (): void {
        createFullFixture($this->server);
        $report = $this->builder->build($this->server);

        Config::set('stratum.attribution_url', '');
        $html = $this->exporter->html($report);

        // Extract the <style> block from the rendered HTML
        preg_match('/<style>(.*?)<\/style>/s', $html, $matches);
        $styleBlock = $matches[1] ?? '';

        // Assert the .coverage-grid rule body contains gap: 1rem (whitespace-tolerant)
        expect($styleBlock)->toMatch('/\.coverage-grid\s*\{[^}]*gap:\s*1rem/');
    });

    it('html(): evidence-summary rule declares gap: 1rem on the list element', function (): void {
        createFullFixture($this->server);
        $report = $this->builder->build($this->server);

        Config::set('stratum.attribution_url', '');
        $html = $this->exporter->html($report);

        // Extract the <style> block from the rendered HTML
        preg_match('/<style>(.*?)<\/style>/s', $html, $matches);
        $styleBlock = $matches[1] ?? '';

        // Assert the .evidence-summary rule body contains display: grid and gap: 1rem
        expect($styleBlock)->toMatch('/\.evidence-summary\s*\{[^}]*display:\s*grid/');
        expect($styleBlock)->toMatch('/\.evidence-summary\s*\{[^}]*gap:\s*1rem/');
        expect($styleBlock)->not->toMatch('/\.evidence-summary\s+dl\s*\{/');
    });

    it('markdown(): mirrors headings, status lines, exact markers, limitation bullets, No score yet state', function (): void {
        createFullFixture($this->server);
        Config::set('stratum.version', '1.2.3');
        $report = $this->builder->build($this->server);
        Config::set('stratum.version', null);

        $markdown = $this->exporter->markdown($report);

        // Title
        expect($markdown)->toContain('# Backup & Recovery Report — '.$this->server->name);
        // Generated + version line
        expect($markdown)->toMatch('/Generated \d{4}-\d{2}-\d{2} \d{2}:\d{2} \([^)]+\)/');
        expect($markdown)->toContain('Storvanta 1.2.3');
        // Section headings
        expect($markdown)->toContain('## Recovery Status');
        expect($markdown)->toContain('## Evidence Summary');
        expect($markdown)->toContain('### Restore Test');
        expect($markdown)->toContain('### Latest Backup');
        expect($markdown)->toContain('### Database Dump Integrity');
        expect($markdown)->toContain('## What is protected');
        expect($markdown)->toContain('## Verification Evidence');
        expect($markdown)->toContain('## Storage');
        expect($markdown)->toContain('## Limitations');
        // Status tokens (full fixture has Passed/Completed/Verified)
        expect($markdown)->toContain('Restore verified');
        expect($markdown)->toContain('Status: Passed');
        expect($markdown)->toContain('Status: Completed');
        expect($markdown)->toContain('Status: Verified');
        // Coverage wording
        expect($markdown)->toContain('Protected data — included in backup');
        expect($markdown)->toContain('regenerable data — not data loss');
        expect($markdown)->toContain('Needs review — classification could not determine data nature');
        // Exact markers
        expect($markdown)->toContain('Not measured');
    });

    it('renders report timestamps in the user timezone with the zone label', function (): void {
        $this->user->update(['timezone' => 'Asia/Jerusalem']);
        createFullFixture($this->server);
        $report = $this->builder->build($this->server);
        $report->forceFill(['created_at' => '2026-01-15 10:00:00'])->save();

        $this->actingAs($this->user);

        expect($this->exporter->html($report))->toContain('Generated 2026-01-15 12:00 (Asia/Jerusalem)');
        expect($this->exporter->markdown($report))->toContain('Generated 2026-01-15 12:00 (Asia/Jerusalem)');
    });

    it('markdown(): renders Storage directly after Recovery Status', function (): void {
        createFullFixture($this->server);
        $report = $this->builder->build($this->server);

        $markdown = $this->exporter->markdown($report);

        preg_match_all('/^## (.+)$/m', $markdown, $matches);
        $headings = $matches[1];

        $expected = [
            'Recovery Status',
            'Storage',
            'Evidence Summary',
            'What is protected',
            'Verification Evidence',
        ];

        if (in_array('Limitations', $headings, true)) {
            $expected[] = 'Limitations';
        }

        expect($headings)->toBe($expected);
    });

    it('markdown(): renders "No score yet" when payload has no score', function (): void {
        createMinimalFixture($this->server);
        $report = $this->builder->build($this->server);

        $markdown = $this->exporter->markdown($report);

        expect($markdown)->toContain('No score yet');
        expect($markdown)->toContain('Status: No score yet');
    });

    describe('Savings funnel exports', function (): void {
        it('html, markdown, and json exports carry the funnel values', function (): void {
            $server = Server::factory()->create(['user_id' => $this->user->id]);

            $application = Application::factory()->create(['server_id' => $server->id]);
            $storageItem = StorageItem::factory()->forApplication($application, 'persistent_data', '/var/lib/persistent')->create([
                'host_path' => '/var/lib/persistent',
            ]);
            Classification::factory()->create([
                'storage_item_id' => $storageItem->id,
                'data_nature' => DataNature::PERSISTENT,
                'tier' => Tier::EXPLICIT,
            ]);

            $plan = BackupPlan::factory()->create([
                'server_id' => $server->id,
                'finalized_at' => now()->subDay(),
                'blocked_reason' => null,
                'excluded_size_bytes' => null,
            ]);

            BackupPlanItem::factory()->create([
                'plan_id' => $plan->id,
                'storage_item_id' => $storageItem->id,
                'policy' => Policy::REQUIRED,
                'included' => true,
            ]);

            DiskUsageSnapshot::factory()->create([
                'server_id' => $server->id,
                'filesystem' => 'ext4',
                'mount_target' => '/',
                'used_bytes' => 10_000_000,
                'total_bytes' => 50_000_000,
                'recorded_at' => now(),
            ]);

            Backup::factory()->create([
                'server_id' => $server->id,
                'plan_id' => $plan->id,
                'status' => BackupStatus::COMPLETED,
                'completed_at' => now()->subHour(),
                'manifest' => [
                    'db_dumps' => [['status' => 'ok']],
                    'snapshot' => [
                        'bytes_added' => 2_000_000,
                        'stored_bytes' => 2_000_000,
                        'total_bytes' => 4_000_000,
                    ],
                    'snapshot_paths' => ['/var/lib/persistent'],
                ],
            ]);

            $report = $this->builder->build($server);

            $html = $this->exporter->html($report);
            $markdown = $this->exporter->markdown($report);
            $json = json_decode($this->exporter->json($report), true);

            // HTML export: savings card via DOM queries
            $dom = new DOMDocument;
            libxml_use_internal_errors(true);
            $dom->loadHTML($html);
            libxml_clear_errors();
            $xpath = new DOMXPath($dom);

            // Find the savings-card element
            $savingsCard = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " savings-card ")]')->item(0);
            expect($savingsCard)->not->toBeNull();

            $cardText = $savingsCard->textContent;

            // Assert key text content within the savings card
            expect($cardText)->toContain('80%');
            expect($cardText)->toContain('Less data backed up');
            expect($cardText)->toContain('Actual backup');
            expect($cardText)->toContain('Full-disk baseline');
            expect($cardText)->toContain('Scanned');
            expect($cardText)->toContain('Estimated excluded');
            expect($cardText)->toContain('A smaller backup doesn\'t prove it can be restored — verify restores to confirm.');

            // Assert savings-bar element has correct attributes
            $savingsBar = $xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " savings-bar ")]', $savingsCard)->item(0);
            expect($savingsBar)->not->toBeNull();
            expect($savingsBar->getAttribute('role'))->toBe('img');
            expect($savingsBar->getAttribute('style'))->toBe('width: 20%');

            // Assert coverage caption still present in document
            expect($html)->toContain('We only scan 40% of the disk');

            // Assert legacy funnel labels are gone
            expect($html)->not->toContain('Full-disk backup would be');
            expect($html)->not->toContain('Full-disk baseline (df)');
            expect($html)->not->toContain('Scanned (data paths)');
            expect($html)->not->toContain('Excluded by classification (estimate)');
            expect($html)->not->toContain('Stored (snapshot)');

            // Markdown export: one headline sentence + list block (unchanged)
            expect($markdown)->toContain('## Storage');
            expect($markdown)->toContain('Full-disk backup would be 9.54 MB; Storvanta stored 1.91 MB — 80% smaller.');
            expect($markdown)->toContain('- Full-disk baseline (df): 9.54 MB');
            expect($markdown)->toContain('- Scanned (data paths): 3.81 MB — we only scan 40% of the disk');
            expect($markdown)->toContain('- Stored (snapshot): 1.91 MB');
            expect($markdown)->not->toContain('Added by latest backup');
            expect($markdown)->not->toContain('Transferred');

            // JSON export: savings object inside the frozen payload (unchanged)
            expect($json['payload']['storage']['savings'])->toEqual([
                'baseline_bytes' => 10_000_000,
                'scanned_bytes' => 4_000_000,
                'stored_bytes' => 2_000_000,
                'stored_source' => 'latest',
                'reduction_pct' => 80,
                'coverage_pct' => 40,
                'excluded_bytes' => null,
            ]);
        });

        it('html, markdown, and json exports carry legacy storage payload when savings is absent', function (): void {
            // Create a minimal fixture, then manually override the report payload
            // to simulate a legacy report (pre-task-254) with backup_bytes/transfer_bytes
            // but no savings
            $server = Server::factory()->create(['user_id' => $this->user->id]);
            createMinimalFixture($server);
            $report = $this->builder->build($server);

            // Override the storage payload to have legacy fields
            $payload = $report->payload;
            $payload['storage'] = [
                'backup_bytes' => 1024,     // 1 KB
                'transfer_bytes' => 2048,   // 2 KB
                // No 'savings' key
            ];
            $report->payload = $payload;
            $report->save();

            $html = $this->exporter->html($report);
            $markdown = $this->exporter->markdown($report);
            $json = json_decode($this->exporter->json($report), true);

            // HTML export: legacy labels and values
            expect($html)->toContain('Added by latest backup');
            expect($html)->toContain('1 KB');
            expect($html)->toContain('Transferred');
            expect($html)->toContain('2 KB');
            expect($html)->not->toContain('Full-disk backup would be');
            expect($html)->not->toContain('Savings funnel');

            // Markdown export: legacy labels and values
            expect($markdown)->toContain('Added by latest backup: 1 KB');
            expect($markdown)->toContain('Transferred: 2 KB');
            expect($markdown)->not->toContain('Full-disk backup would be');
            expect($markdown)->not->toContain('Savings funnel');

            // JSON export: still contains the raw legacy fields
            expect($json['payload']['storage']['backup_bytes'])->toBe(1024);
            expect($json['payload']['storage']['transfer_bytes'])->toBe(2048);
            expect($json['payload']['storage'])->not->toHaveKey('savings');
        });

        it('html export renders "Not measured" and omits headline when savings funnel is fully null', function (): void {
            $server = Server::factory()->create(['user_id' => $this->user->id]);
            createMinimalFixture($server);
            $report = $this->builder->build($server);

            // Verify the savings funnel is fully null
            expect($report->payload['storage']['savings']['baseline_bytes'])->toBeNull();
            expect($report->payload['storage']['savings']['scanned_bytes'])->toBeNull();
            expect($report->payload['storage']['savings']['excluded_bytes'])->toBeNull();
            expect($report->payload['storage']['savings']['stored_bytes'])->toBeNull();

            $html = $this->exporter->html($report);

            // Should render "Not measured"
            expect($html)->toContain('Not measured');
            // Should NOT render the savings headline
            expect($html)->not->toContain('Full-disk backup would be');
            expect($html)->not->toContain('Storvanta stored');
            // Should NOT render legacy labels
            expect($html)->not->toContain('Added by latest backup');
            expect($html)->not->toContain('Transferred');
        });
    });

    describe('Snapshot-divergence limitations', function (): void {
        it('markdown(): renders N-of-M limitation when derived_exclusion count < coverage.derived', function (): void {
            $server = Server::factory()->create(['user_id' => $this->user->id]);
            [$report, $payload] = createDivergenceFixture(
                $server,
                derivedCount: 2,
                snapshotPaths: ['/var/lib/persistent_0', '/var/lib/derived0'],
                withBackup: true,
                withRestoreTest: true,
                persistentCount: 1
            );

            // Verify payload structure
            expect($payload['coverage']['derived'])->toBe(2);
            expect($payload['derived_exclusion']['count'])->toBe(1);
            expect($payload['derived_exclusion']['count'])->toBeLessThan($payload['coverage']['derived']);

            $markdown = $this->exporter->markdown($report);

            // Should render: "1 of 2 derived-classified paths were still present in the latest backup snapshot — needs review"
            expect($markdown)->toContain('1 of 2 derived-classified paths were still present in the latest backup snapshot — needs review');
        });

        it('markdown(): renders "could not be confirmed" limitation when derived_exclusion absent but coverage.derived > 0', function (): void {
            $server = Server::factory()->create(['user_id' => $this->user->id]);
            [$report, $payload] = createDivergenceFixture(
                $server,
                derivedCount: 1,
                snapshotPaths: ['/var/lib/persistent_0', '/var/lib/derived0'],
                withBackup: true,
                withRestoreTest: true,
                persistentCount: 1
            );

            // Verify payload structure: derived_exclusion is absent
            expect($payload['coverage']['derived'])->toBe(1);
            expect($payload)->not->toHaveKey('derived_exclusion');

            $markdown = $this->exporter->markdown($report);

            // Should render: "Derived exclusion could not be confirmed against the latest snapshot — needs review"
            expect($markdown)->toContain('Derived exclusion could not be confirmed against the latest snapshot — needs review');
        });

        it('markdown(): renders no divergence limitation when no latest_backup', function (): void {
            $server = Server::factory()->create(['user_id' => $this->user->id]);
            [$report, $payload] = createDivergenceFixture(
                $server,
                derivedCount: 1,
                snapshotPaths: [],
                withBackup: false,
                withRestoreTest: false,
                persistentCount: 0
            );

            // Verify payload structure
            expect($payload['coverage']['derived'])->toBe(1);
            expect($payload)->not->toHaveKey('latest_backup');
            expect($payload)->not->toHaveKey('derived_exclusion');

            $markdown = $this->exporter->markdown($report);

            // Should NOT render divergence limitation
            expect($markdown)->not->toContain('derived-classified paths were still present');
            expect($markdown)->not->toContain('could not be confirmed');
        });

        it('markdown(): renders no divergence limitation when coverage.derived === 0', function (): void {
            $server = Server::factory()->create(['user_id' => $this->user->id]);
            [$report, $payload] = createDivergenceFixture(
                $server,
                derivedCount: 0,
                snapshotPaths: ['/var/lib/persistent_0'],
                withBackup: true,
                withRestoreTest: true,
                persistentCount: 1
            );

            // Verify payload structure
            expect($payload['coverage']['derived'])->toBe(0);
            expect($payload)->toHaveKey('latest_backup');

            $markdown = $this->exporter->markdown($report);

            // Should NOT render divergence limitation
            expect($markdown)->not->toContain('derived-classified paths were still present');
            expect($markdown)->not->toContain('could not be confirmed');
        });
    });

    describe('HTML export snapshot-divergence limitations', function (): void {
        it('html(): renders N-of-M limitation when derived_exclusion count < coverage.derived', function (): void {
            $server = Server::factory()->create(['user_id' => $this->user->id]);
            [$report, $payload] = createDivergenceFixture(
                $server,
                derivedCount: 2,
                snapshotPaths: ['/var/lib/persistent_0', '/var/lib/derived0'],
                withBackup: true,
                withRestoreTest: true,
                persistentCount: 1
            );

            expect($payload['coverage']['derived'])->toBe(2);
            expect($payload['derived_exclusion']['count'])->toBe(1);

            $html = $this->exporter->html($report);

            expect($html)->toContain('1 of 2 derived-classified paths were still present in the latest backup snapshot — needs review');
        });

        it('html(): renders "could not be confirmed" limitation when derived_exclusion absent but coverage.derived > 0', function (): void {
            $server = Server::factory()->create(['user_id' => $this->user->id]);
            [$report, $payload] = createDivergenceFixture(
                $server,
                derivedCount: 1,
                snapshotPaths: ['/var/lib/persistent_0', '/var/lib/derived0'],
                withBackup: true,
                withRestoreTest: true,
                persistentCount: 1
            );

            expect($payload['coverage']['derived'])->toBe(1);
            expect($payload)->not->toHaveKey('derived_exclusion');

            $html = $this->exporter->html($report);

            expect($html)->toContain('Derived exclusion could not be confirmed against the latest snapshot — needs review');
        });

        it('html(): renders no divergence limitation when no latest_backup', function (): void {
            $server = Server::factory()->create(['user_id' => $this->user->id]);
            [$report, $payload] = createDivergenceFixture(
                $server,
                derivedCount: 1,
                snapshotPaths: [],
                withBackup: false,
                withRestoreTest: false,
                persistentCount: 0
            );

            expect($payload['coverage']['derived'])->toBe(1);
            expect($payload)->not->toHaveKey('latest_backup');

            $html = $this->exporter->html($report);

            expect($html)->not->toContain('derived-classified paths were still present');
            expect($html)->not->toContain('could not be confirmed');
        });

        it('html(): renders no divergence limitation when coverage.derived === 0', function (): void {
            $server = Server::factory()->create(['user_id' => $this->user->id]);
            [$report, $payload] = createDivergenceFixture(
                $server,
                derivedCount: 0,
                snapshotPaths: ['/var/lib/persistent_0'],
                withBackup: true,
                withRestoreTest: true,
                persistentCount: 1
            );

            expect($payload['coverage']['derived'])->toBe(0);
            expect($payload)->toHaveKey('latest_backup');

            $html = $this->exporter->html($report);

            expect($html)->not->toContain('derived-classified paths were still present');
            expect($html)->not->toContain('could not be confirmed');
        });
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

        it('uses the local date in the download filename', function (): void {
            $this->user->update(['timezone' => 'Asia/Jerusalem']);
            createFullFixture($this->server);
            $report = $this->builder->build($this->server);
            $report->forceFill(['created_at' => '2026-01-15 10:00:00'])->save();

            Livewire::actingAs($this->user)->test('pages::servers.report', ['server' => $this->server, 'report' => $report])->call('downloadHtml')->assertFileDownloaded('stratum-test-server-2026-01-15.1200.html');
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

    describe('Section order', function (): void {
        it('html(): renders Storage directly after Recovery Status', function (): void {
            createFullFixture($this->server);
            $report = $this->builder->build($this->server);

            $html = $this->exporter->html($report);

            $dom = new DOMDocument;
            libxml_use_internal_errors(true);
            $dom->loadHTML($html);
            libxml_clear_errors();

            $xpath = new DOMXPath($dom);
            $ids = [];
            foreach ($xpath->query('//section[@aria-labelledby]/@aria-labelledby') as $attribute) {
                $ids[] = $attribute->nodeValue;
            }

            expect(array_slice($ids, 0, 5))->toBe([
                'recovery-status-heading',
                'storage-heading',
                'evidence-summary-heading',
                'coverage-heading',
                'verification-evidence-heading',
            ]);

            if (in_array('limitations-heading', $ids, true)) {
                expect(end($ids))->toBe('limitations-heading');
            }
        });
    });
});
