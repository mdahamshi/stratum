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
use App\Models\VerificationRun;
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
            $this->freezeTime();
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
                ->assertSee('data-test="backup-savings-card"', false)
                ->assertSee('1 KB') // stored_bytes humanized
                ->assertSee('2 KB'); // scanned_bytes humanized

            $this->travelBack();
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

        describe('Savings funnel', function (): void {
            it('renders the savings hero card from a fixture-filled snapshot', function (): void {
                $application = Application::factory()->create(['server_id' => $this->server->id]);

                $storageItem = StorageItem::factory()->forApplication($application, 'persistent_data', '/var/lib/persistent')->create([
                    'host_path' => '/var/lib/persistent',
                ]);
                Classification::factory()->create([
                    'storage_item_id' => $storageItem->id,
                    'data_nature' => DataNature::PERSISTENT,
                    'tier' => Tier::EXPLICIT,
                ]);

                $plan = BackupPlan::factory()->create([
                    'server_id' => $this->server->id,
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

                // Baseline (df): 10 MB on an ext4 filesystem mounted at /
                DiskUsageSnapshot::factory()->create([
                    'server_id' => $this->server->id,
                    'filesystem' => 'ext4',
                    'mount_target' => '/',
                    'used_bytes' => 10_000_000,
                    'total_bytes' => 50_000_000,
                    'recorded_at' => now(),
                ]);

                $backup = Backup::factory()->create([
                    'server_id' => $this->server->id,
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

                $report = $this->builder->build($this->server);

                expect($report->payload['storage']['savings']['baseline_bytes'])->toBe(10_000_000);
                expect($report->payload['storage']['savings']['scanned_bytes'])->toBe(4_000_000);
                expect($report->payload['storage']['savings']['stored_bytes'])->toBe(2_000_000);
                expect($report->payload['storage']['savings']['reduction_pct'])->toBe(80);

                Livewire::actingAs($this->user)
                    ->test('pages::servers.report', ['server' => $this->server, 'report' => $report])
                    ->assertStatus(200)
                    ->assertSee('80%')
                    ->assertSee('9.54 MB') // baseline humanized
                    ->assertSee('1.91 MB') // stored humanized
                    ->assertSee('3.81 MB') // scanned humanized
                    ->assertDontSee('Full-disk backup would be')
                    ->assertDontSee('Full-disk baseline (df)')
                    ->assertDontSee('Scanned (data paths)')
                    ->assertDontSee('Excluded by classification (estimate)')
                    ->assertDontSee('Stored (snapshot)')
                    ->assertDontSee('We only scan')
                    ->assertDontSee('Added by latest backup')
                    ->assertDontSee('Transferred')
                    ->assertSee('data-test="backup-savings-card"', false);
            });

            it('renders "Not measured" when the savings funnel is fully null', function (): void {
                createMinimalFixture($this->server);
                $report = $this->builder->build($this->server);

                expect($report->payload['storage']['savings']['baseline_bytes'])->toBeNull();
                expect($report->payload['storage']['savings']['stored_bytes'])->toBeNull();

                Livewire::actingAs($this->user)
                    ->test('pages::servers.report', ['server' => $this->server, 'report' => $report])
                    ->assertStatus(200)
                    ->assertSee('Not measured')
                    ->assertDontSee('Full-disk backup would be')
                    ->assertDontSee('Storvanta stored')
                    ->assertDontSee('Added by latest backup')
                    ->assertDontSee('Transferred')
                    ->assertDontSee('We only scan')
                    ->assertDontSee('data-test="backup-savings-card"', false);
            });

            it('renders legacy storage payload with backup_bytes and transfer_bytes when savings is absent', function (): void {
                // Create a minimal fixture, then manually override the report payload
                // to simulate a legacy report (pre-task-254) with backup_bytes/transfer_bytes
                // but no savings
                createMinimalFixture($this->server);
                $report = $this->builder->build($this->server);

                // Override the storage payload to have legacy fields
                $payload = $report->payload;
                $payload['storage'] = [
                    'backup_bytes' => 1024,     // 1 KB
                    'transfer_bytes' => 2048,   // 2 KB
                    // No 'savings' key
                ];
                $report->payload = $payload;
                $report->save();

                Livewire::actingAs($this->user)
                    ->test('pages::servers.report', ['server' => $this->server, 'report' => $report])
                    ->assertStatus(200)
                    ->assertSee('Added by latest backup')
                    ->assertSee('1 KB')
                    ->assertSee('Transferred')
                    ->assertSee('2 KB')
                    ->assertDontSee('Full-disk backup would be')
                    ->assertDontSee('Savings funnel')
                    ->assertDontSee('data-test="backup-savings-card"', false);
            });

            it('renders legacy storage payload with only backup_bytes (no transfer_bytes, no savings)', function (): void {
                // Simulate a legacy report with only backup_bytes set
                createMinimalFixture($this->server);
                $report = $this->builder->build($this->server);

                $payload = $report->payload;
                $payload['storage'] = [
                    'backup_bytes' => 1024,     // 1 KB
                    // No 'transfer_bytes', no 'savings'
                ];
                $report->payload = $payload;
                $report->save();

                Livewire::actingAs($this->user)
                    ->test('pages::servers.report', ['server' => $this->server, 'report' => $report])
                    ->assertStatus(200)
                    ->assertSee('Added by latest backup')
                    ->assertSee('1 KB')
                    ->assertSee('Transferred')
                    ->assertSee('Not measured')  // transfer_bytes falls back to Not measured
                    ->assertDontSee('Full-disk backup would be')
                    ->assertDontSee('Savings funnel')
                    ->assertDontSee('data-test="backup-savings-card"', false);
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

            it('has valid HTML structure: savings card is a direct child of the storage section', function (): void {
                // Create a fixture with savings data to trigger the savings funnel
                $application = Application::factory()->create(['server_id' => $this->server->id]);

                $storageItem = StorageItem::factory()->forApplication($application, 'persistent_data', '/var/lib/persistent')->create([
                    'host_path' => '/var/lib/persistent',
                ]);
                Classification::factory()->create([
                    'storage_item_id' => $storageItem->id,
                    'data_nature' => DataNature::PERSISTENT,
                    'tier' => Tier::EXPLICIT,
                ]);

                $plan = BackupPlan::factory()->create([
                    'server_id' => $this->server->id,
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
                    'server_id' => $this->server->id,
                    'filesystem' => 'ext4',
                    'mount_target' => '/',
                    'used_bytes' => 10_000_000,
                    'total_bytes' => 50_000_000,
                    'recorded_at' => now(),
                ]);

                $backup = Backup::factory()->create([
                    'server_id' => $this->server->id,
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

                $report = $this->builder->build($this->server);

                $component = Livewire::actingAs($this->user)
                    ->test('pages::servers.report', ['server' => $this->server, 'report' => $report])
                    ->assertStatus(200);

                $html = $component->html();

                // Parse the HTML to verify structure
                $dom = new DOMDocument;
                libxml_use_internal_errors(true);
                $dom->loadHTML($html);
                libxml_clear_errors();

                // Find the storage section by its heading
                $xpath = new DOMXPath($dom);
                $storageHeading = $xpath->query('//h2[@id="storage-heading"]')->item(0);
                expect($storageHeading)->not->toBeNull();

                $storageSection = $storageHeading->parentNode;
                expect($storageSection)->not->toBeNull();

                // The card should be a direct child of the storage section
                $card = $xpath->query('.//*[@data-test="backup-savings-card"]', $storageSection)->item(0);
                expect($card)->not->toBeNull();
                expect($card->parentNode)->toBe($storageSection);

                // No dl should render for non-empty savings fixture
                $dl = $xpath->query('.//dl', $storageSection)->item(0);
                expect($dl)->toBeNull();
            });
        });
    });

    describe('Backup savings card color modes', function (): void {
        $savings = [
            'baseline_bytes' => 10_000_000,
            'scanned_bytes' => 4_000_000,
            'stored_bytes' => 2_000_000,
            'excluded_bytes' => 1_000_000,
            'reduction_pct' => 80,
            'stored_source' => 'latest',
            'coverage_pct' => 40,
        ];

        it('renders the savings hero card with same-value paper-mode color twins', function () use ($savings): void {
            $view = $this->blade('<x-backup-savings-card :savings="$savings" :paper="true" />', ['savings' => $savings]);

            $view->assertSee('80%')
                ->assertSee('Less data backed up')
                ->assertSee('1.91 MB')
                ->assertSee('9.54 MB')
                ->assertSee('3.81 MB')
                ->assertSee('976.6 KB')
                ->assertSee('bg-white dark:bg-white')
                ->assertSee('text-zinc-900 dark:text-zinc-900')
                ->assertSee('text-zinc-500 dark:text-zinc-500')
                ->assertSee('bg-zinc-200 dark:bg-zinc-200')
                ->assertSee('border-zinc-200 pt-5 dark:border-zinc-200')
                ->assertSee('text-[#10796b]')
                ->assertSee('bg-[#10796b]/10')
                ->assertSee('border-zinc-200 dark:border-zinc-200')
                ->assertDontSee('text-zinc-900 dark:text-white')
                ->assertDontSee('text-zinc-500 dark:text-zinc-400')
                ->assertDontSee('bg-zinc-200 dark:bg-white/10')
                ->assertDontSee('border-zinc-200 pt-5 dark:border-white/10')
                ->assertDontSee('text-recovery-teal');
        });

        it('renders the unchanged app-mode color defaults without paper', function () use ($savings): void {
            $view = $this->blade('<x-backup-savings-card :savings="$savings" />', ['savings' => $savings]);

            $view->assertSee('text-zinc-900 dark:text-white')
                ->assertSee('text-zinc-500 dark:text-zinc-400')
                ->assertSee('bg-zinc-200 dark:bg-white/10')
                ->assertSee('border-zinc-200 pt-5 dark:border-white/10')
                ->assertSee('text-recovery-teal');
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
            $this->freezeTime();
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

            $this->travelBack();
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

    describe('Button fix — icon and label on one row', function (): void {
        it('renders each action button with icon and label in a single flex-row container', function (): void {
            createFullFixture($this->server);
            $report = $this->builder->build($this->server);

            $component = Livewire::actingAs($this->user)
                ->test('pages::servers.report', ['server' => $this->server, 'report' => $report])
                ->assertStatus(200);

            $html = $component->html();

            // Structural assertion: for each action button, the wrapper span (inline-flex items-center gap-1)
            // and the SVG icon must both sit INSIDE the button element.
            // This fails on pre-fix markup where the icon is a direct child of the button without the wrapper.
            foreach (['download-html', 'download-json', 'copy-markdown'] as $dataTest) {
                $pattern = '/data-test="'.$dataTest.'"(?:(?!<\/button>).)*<span class="inline-flex items-center gap-1">(?:(?!<\/button>).)*<svg/s';
                expect(preg_match($pattern, $html))->toBe(1);
            }
        });
    });

    describe('Focal recovery status', function (): void {
        it('renders "Not yet verified" when latest backup completed but no passed restore test exists', function (): void {
            // Create fixture with completed backup but NO restore test (or failed restore test)
            $application = Application::factory()->create(['server_id' => $this->server->id]);

            $persistentItem = StorageItem::factory()->forApplication($application, 'persistent_data', '/var/lib/persistent')->create([
                'host_path' => '/var/lib/persistent',
            ]);
            $persistentClassification = Classification::factory()->create([
                'storage_item_id' => $persistentItem->id,
                'data_nature' => DataNature::PERSISTENT,
                'tier' => Tier::EXPLICIT,
            ]);

            $plan = BackupPlan::factory()->create([
                'server_id' => $this->server->id,
                'finalized_at' => now()->subDay(),
                'blocked_reason' => null,
            ]);

            BackupPlanItem::factory()->create([
                'plan_id' => $plan->id,
                'storage_item_id' => $persistentItem->id,
                'classification_id' => $persistentClassification->id,
                'policy' => Policy::REQUIRED,
            ]);

            $backup = Backup::factory()->create([
                'server_id' => $this->server->id,
                'plan_id' => $plan->id,
                'status' => BackupStatus::COMPLETED,
                'completed_at' => now()->subHour(),
                'manifest' => [
                    'db_dumps' => [['status' => 'ok']],
                    'snapshot' => ['bytes_added' => 1024, 'total_bytes' => 2048],
                    'snapshot_paths' => ['/var/lib/persistent'],
                ],
            ]);

            // NO RecoveryScore row — score omitted entirely
            // NO VerificationRun (restore test)

            $report = $this->builder->build($this->server);

            Livewire::actingAs($this->user)
                ->test('pages::servers.report', ['server' => $this->server, 'report' => $report])
                ->assertStatus(200)
                ->assertSee('Not yet verified')
                ->assertDontSee('Restore verified')
                ->assertDontSee('Verification failed')
                ->assertDontSee('No score yet');
        });
    });

    describe('What is protected — coverage with plain-language lines', function (): void {
        it('renders "Needs review" framing for unresolved coverage count', function (): void {
            createFullFixture($this->server);
            $report = $this->builder->build($this->server);

            Livewire::actingAs($this->user)
                ->test('pages::servers.report', ['server' => $this->server, 'report' => $report])
                ->assertStatus(200)
                ->assertSee('Needs review')
                ->assertSee('Unresolved');
        });

        it('renders derived as excluded with regenerable data explanation', function (): void {
            createFullFixture($this->server);
            $report = $this->builder->build($this->server);

            Livewire::actingAs($this->user)
                ->test('pages::servers.report', ['server' => $this->server, 'report' => $report])
                ->assertStatus(200)
                ->assertSee('Excluded from backup')
                ->assertSee('regenerable')
                ->assertSee('Derived');
        });

        it('renders persistent as protected data', function (): void {
            createFullFixture($this->server);
            $report = $this->builder->build($this->server);

            Livewire::actingAs($this->user)
                ->test('pages::servers.report', ['server' => $this->server, 'report' => $report])
                ->assertStatus(200)
                ->assertSee('Protected')
                ->assertSee('Persistent');
        });
    });

    describe('Footer', function (): void {
        it('renders "Generated by Storvanta" with generation date and stratum_version', function (): void {
            $this->freezeTime();
            createFullFixture($this->server);
            Config::set('stratum.version', '1.2.3');
            $report = $this->builder->build($this->server);
            Config::set('stratum.version', null);

            Livewire::actingAs($this->user)
                ->test('pages::servers.report', ['server' => $this->server, 'report' => $report])
                ->assertStatus(200)
                ->assertSee('Generated by Storvanta')
                ->assertSee('1.2.3')
                ->assertSee($report->created_at->diffForHumans());

            $this->travelBack();
        });

        it('omits attribution link when config is empty', function (): void {
            createFullFixture($this->server);
            Config::set('stratum.attribution_url', '');
            $report = $this->builder->build($this->server);
            Config::set('stratum.attribution_url', '');

            Livewire::actingAs($this->user)
                ->test('pages::servers.report', ['server' => $this->server, 'report' => $report])
                ->assertStatus(200)
                ->assertDontSee('stratum.dev'); // No attribution link rendered
        });

        it('renders attribution link when config is set', function (): void {
            createFullFixture($this->server);
            Config::set('stratum.attribution_url', 'https://example.com/attribution');
            $report = $this->builder->build($this->server);
            // Keep config set for render time (attributionUrl reads config at render)

            Livewire::actingAs($this->user)
                ->test('pages::servers.report', ['server' => $this->server, 'report' => $report])
                ->assertStatus(200)
                ->assertSee('https://example.com/attribution');

            Config::set('stratum.attribution_url', '');
        });
    });

    describe('Dark-mode paper invariance', function (): void {
        it('dark: utilities inside article.report-paper equal their light twins — no charcoal stripes, no prose-invert', function (): void {
            createFullFixture($this->server);
            $report = $this->builder->build($this->server);

            $component = Livewire::actingAs($this->user)
                ->test('pages::servers.report', ['server' => $this->server, 'report' => $report])
                ->assertStatus(200);

            $html = $component->html();

            // Extract only the article.report-paper subtree — the print-style artifact
            // The page shell legitimately carries its own dark: utilities; we scope to the paper only.
            expect(preg_match('/<article[^>]*report-paper.*?<\/article>/s', $html, $matches))->toBe(1);
            $paperHtml = $matches[0];

            // Absent from the paper: all drifted dark: utilities
            expect($paperHtml)->not->toContain('dark:bg-zinc-800');
            expect($paperHtml)->not->toContain('dark:bg-zinc-700');
            expect($paperHtml)->not->toContain('dark:bg-amber-900/20');
            expect($paperHtml)->not->toContain('dark:text-amber-300');
            expect($paperHtml)->not->toContain('dark:text-red-400');
            expect($paperHtml)->not->toContain('dark:text-zinc-300');
            expect($paperHtml)->not->toContain('dark:prose-invert');

            // Present in the paper: corrected twins that render with createFullFixture + the marker class
            expect($paperHtml)->toContain('report-paper');
            expect($paperHtml)->toContain('dark:bg-zinc-100');       // Unresolved row (renders with count 0)
            expect($paperHtml)->toContain('dark:bg-zinc-50');        // Evidence summary items
            expect($paperHtml)->toContain('dark:bg-emerald-50');     // Persistent coverage
            expect($paperHtml)->toContain('dark:bg-amber-50');       // Derived coverage
            expect($paperHtml)->toContain('dark:text-zinc-700');     // Badge, storage, etc.
        });
    });

    describe('Snapshot-divergence limitations', function (): void {
        it('renders N-of-M limitation when derived_exclusion count < coverage.derived', function (): void {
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

            Livewire::actingAs($this->user)
                ->test('pages::servers.report', ['server' => $server, 'report' => $report])
                ->assertStatus(200)
                ->assertSee('1 of 2 derived-classified paths were still present in the latest backup snapshot — needs review');
        });

        it('renders "could not be confirmed" limitation when derived_exclusion absent but coverage.derived > 0', function (): void {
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

            Livewire::actingAs($this->user)
                ->test('pages::servers.report', ['server' => $server, 'report' => $report])
                ->assertStatus(200)
                ->assertSee('Derived exclusion could not be confirmed against the latest snapshot — needs review');
        });

        it('renders no divergence limitation when no latest_backup', function (): void {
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

            Livewire::actingAs($this->user)
                ->test('pages::servers.report', ['server' => $server, 'report' => $report])
                ->assertStatus(200)
                ->assertDontSee('derived-classified paths were still present')
                ->assertDontSee('could not be confirmed');
        });

        it('renders no divergence limitation when coverage.derived === 0', function (): void {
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

            Livewire::actingAs($this->user)
                ->test('pages::servers.report', ['server' => $server, 'report' => $report])
                ->assertStatus(200)
                ->assertDontSee('derived-classified paths were still present')
                ->assertDontSee('could not be confirmed');
        });
    });

    describe('Section order', function (): void {
        it('renders Storage directly after Recovery Status', function (): void {
            createFullFixture($this->server);
            $report = $this->builder->build($this->server);

            $html = Livewire::actingAs($this->user)
                ->test('pages::servers.report', ['server' => $this->server, 'report' => $report])
                ->html();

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
