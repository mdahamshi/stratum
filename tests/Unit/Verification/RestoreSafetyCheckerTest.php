<?php

use App\Enums\LxcMountOutcome;
use App\Enums\ProxmoxGuestType;
use App\Enums\RestoreSafetyResult;
use App\Models\DiskLayoutAdvisory;
use App\Models\Server;
use App\Models\StorageItem;
use App\Services\Verification\RestoreSafetyChecker;
use App\Services\Verification\RestoreSafetyObservation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->checker = new RestoreSafetyChecker;
    $this->server = Server::factory()->create();
    $this->storageItem = StorageItem::factory()->create(['server_id' => $this->server->id]);
});

describe('evaluate', function (): void {
    describe('NEUTRAL when no escalated advisory', function (): void {
        it('returns NEUTRAL when advisory is null', function (): void {
            $observation = new RestoreSafetyObservation(
                healthCheckPassed: true,
                excludedLeakedIntoRestore: false,
                lxcMountOutcome: null,
            );

            $outcome = $this->checker->evaluate(null, ProxmoxGuestType::VM, $observation);

            expect($outcome->result)->toBe(RestoreSafetyResult::NEUTRAL)
                ->and($outcome->reasons)->toContain('No escalated advisory present');
        });
    });

    describe('VM branch', function (): void {
        it('returns PASS when health check passed and no excluded leak', function (): void {
            $advisory = DiskLayoutAdvisory::factory()->create([
                'storage_item_id' => $this->storageItem->id,
            ]);
            $observation = new RestoreSafetyObservation(
                healthCheckPassed: true,
                excludedLeakedIntoRestore: false,
                lxcMountOutcome: null,
            );

            $outcome = $this->checker->evaluate($advisory, ProxmoxGuestType::VM, $observation);

            expect($outcome->result)->toBe(RestoreSafetyResult::PASS)
                ->and($outcome->reasons)->toBeEmpty();
        });

        it('returns FAIL when excluded data leaked into restore', function (): void {
            $advisory = DiskLayoutAdvisory::factory()->create([
                'storage_item_id' => $this->storageItem->id,
            ]);
            $observation = new RestoreSafetyObservation(
                healthCheckPassed: true,
                excludedLeakedIntoRestore: true,
                lxcMountOutcome: null,
            );

            $outcome = $this->checker->evaluate($advisory, ProxmoxGuestType::VM, $observation);

            expect($outcome->result)->toBe(RestoreSafetyResult::FAIL)
                ->and($outcome->reasons)->toContain('Excluded data leaked into restore');
        });

        it('returns FAIL when health check failed', function (): void {
            $advisory = DiskLayoutAdvisory::factory()->create([
                'storage_item_id' => $this->storageItem->id,
            ]);
            $observation = new RestoreSafetyObservation(
                healthCheckPassed: false,
                excludedLeakedIntoRestore: false,
                lxcMountOutcome: null,
            );

            $outcome = $this->checker->evaluate($advisory, ProxmoxGuestType::VM, $observation);

            expect($outcome->result)->toBe(RestoreSafetyResult::FAIL)
                ->and($outcome->reasons)->toContain('Health check failed');
        });

        it('returns FAIL with both reasons when both conditions fail', function (): void {
            $advisory = DiskLayoutAdvisory::factory()->create([
                'storage_item_id' => $this->storageItem->id,
            ]);
            $observation = new RestoreSafetyObservation(
                healthCheckPassed: false,
                excludedLeakedIntoRestore: true,
                lxcMountOutcome: null,
            );

            $outcome = $this->checker->evaluate($advisory, ProxmoxGuestType::VM, $observation);

            expect($outcome->result)->toBe(RestoreSafetyResult::FAIL)
                ->and($outcome->reasons)->toContain('Excluded data leaked into restore')
                ->and($outcome->reasons)->toContain('Health check failed');
        });

        it('ignores lxcMountOutcome for VM branch', function (): void {
            $advisory = DiskLayoutAdvisory::factory()->create([
                'storage_item_id' => $this->storageItem->id,
            ]);
            $observation = new RestoreSafetyObservation(
                healthCheckPassed: true,
                excludedLeakedIntoRestore: false,
                lxcMountOutcome: LxcMountOutcome::SILENTLY_WIPED,
            );

            $outcome = $this->checker->evaluate($advisory, ProxmoxGuestType::VM, $observation);

            expect($outcome->result)->toBe(RestoreSafetyResult::PASS)
                ->and($outcome->reasons)->toBeEmpty();
        });
    });

    describe('LXC branch', function (): void {
        it('returns PASS when mount survived and no excluded leak', function (): void {
            $advisory = DiskLayoutAdvisory::factory()->create([
                'storage_item_id' => $this->storageItem->id,
            ]);
            $observation = new RestoreSafetyObservation(
                healthCheckPassed: true,
                excludedLeakedIntoRestore: false,
                lxcMountOutcome: LxcMountOutcome::SURVIVED,
            );

            $outcome = $this->checker->evaluate($advisory, ProxmoxGuestType::LXC, $observation);

            expect($outcome->result)->toBe(RestoreSafetyResult::PASS)
                ->and($outcome->reasons)->toBeEmpty();
        });

        it('returns PASS when mount recreated per procedure and no excluded leak', function (): void {
            $advisory = DiskLayoutAdvisory::factory()->create([
                'storage_item_id' => $this->storageItem->id,
            ]);
            $observation = new RestoreSafetyObservation(
                healthCheckPassed: true,
                excludedLeakedIntoRestore: false,
                lxcMountOutcome: LxcMountOutcome::RECREATED_PER_PROCEDURE,
            );

            $outcome = $this->checker->evaluate($advisory, ProxmoxGuestType::LXC, $observation);

            expect($outcome->result)->toBe(RestoreSafetyResult::PASS)
                ->and($outcome->reasons)->toBeEmpty();
        });

        it('returns FAIL when mount silently wiped', function (): void {
            $advisory = DiskLayoutAdvisory::factory()->create([
                'storage_item_id' => $this->storageItem->id,
            ]);
            $observation = new RestoreSafetyObservation(
                healthCheckPassed: true,
                excludedLeakedIntoRestore: false,
                lxcMountOutcome: LxcMountOutcome::SILENTLY_WIPED,
            );

            $outcome = $this->checker->evaluate($advisory, ProxmoxGuestType::LXC, $observation);

            expect($outcome->result)->toBe(RestoreSafetyResult::FAIL)
                ->and($outcome->reasons)->toContain('Mount point silently wiped');
        });

        it('returns FAIL when lxcMountOutcome is null', function (): void {
            $advisory = DiskLayoutAdvisory::factory()->create([
                'storage_item_id' => $this->storageItem->id,
            ]);
            $observation = new RestoreSafetyObservation(
                healthCheckPassed: true,
                excludedLeakedIntoRestore: false,
                lxcMountOutcome: null,
            );

            $outcome = $this->checker->evaluate($advisory, ProxmoxGuestType::LXC, $observation);

            expect($outcome->result)->toBe(RestoreSafetyResult::FAIL)
                ->and($outcome->reasons)->toContain('LXC mount outcome not observed');
        });

        it('returns FAIL when excluded data leaked into restore', function (): void {
            $advisory = DiskLayoutAdvisory::factory()->create([
                'storage_item_id' => $this->storageItem->id,
            ]);
            $observation = new RestoreSafetyObservation(
                healthCheckPassed: true,
                excludedLeakedIntoRestore: true,
                lxcMountOutcome: LxcMountOutcome::SURVIVED,
            );

            $outcome = $this->checker->evaluate($advisory, ProxmoxGuestType::LXC, $observation);

            expect($outcome->result)->toBe(RestoreSafetyResult::FAIL)
                ->and($outcome->reasons)->toContain('Excluded data leaked into restore');
        });

        it('returns FAIL with both reasons when both conditions fail', function (): void {
            $advisory = DiskLayoutAdvisory::factory()->create([
                'storage_item_id' => $this->storageItem->id,
            ]);
            $observation = new RestoreSafetyObservation(
                healthCheckPassed: true,
                excludedLeakedIntoRestore: true,
                lxcMountOutcome: LxcMountOutcome::SILENTLY_WIPED,
            );

            $outcome = $this->checker->evaluate($advisory, ProxmoxGuestType::LXC, $observation);

            expect($outcome->result)->toBe(RestoreSafetyResult::FAIL)
                ->and($outcome->reasons)->toContain('Excluded data leaked into restore')
                ->and($outcome->reasons)->toContain('Mount point silently wiped');
        });

        it('healthCheckPassed is not used for LXC branch pass condition', function (): void {
            $advisory = DiskLayoutAdvisory::factory()->create([
                'storage_item_id' => $this->storageItem->id,
            ]);
            $observation = new RestoreSafetyObservation(
                healthCheckPassed: false,
                excludedLeakedIntoRestore: false,
                lxcMountOutcome: LxcMountOutcome::SURVIVED,
            );

            $outcome = $this->checker->evaluate($advisory, ProxmoxGuestType::LXC, $observation);

            expect($outcome->result)->toBe(RestoreSafetyResult::PASS)
                ->and($outcome->reasons)->toBeEmpty();
        });
    });

    describe('Unknown guest type', function (): void {
        it('FAIL closed when guest type is null', function (): void {
            $advisory = DiskLayoutAdvisory::factory()->create([
                'storage_item_id' => $this->storageItem->id,
            ]);
            $observation = new RestoreSafetyObservation(
                healthCheckPassed: true,
                excludedLeakedIntoRestore: false,
                lxcMountOutcome: null,
            );

            $outcome = $this->checker->evaluate($advisory, null, $observation);

            expect($outcome->result)->toBe(RestoreSafetyResult::FAIL)
                ->and($outcome->reasons)->toContain('Guest type unknown');
        });
    });
});
