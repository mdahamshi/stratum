<?php

use App\Models\BackupPlan;
use App\Models\RecoveryScore;
use App\Models\Server;
use App\Models\User;
use App\Models\VerificationRun;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Feature tests for the RecoveryScoreCard Blade component.
 *
 * Renders the anonymous component with the two §5 fixtures from verification-model.md
 * and asserts all display elements: total, six component rows, modifier explanations,
 * and RTO.
 */
beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->server = Server::factory()->create(['user_id' => $this->user->id]);
});

/**
 * Build the §5 94/100 fixture: host with detected DB, no Proxmox guest.
 *
 * backup 20 ✓, DB 20 ✓, persistent 20 ✓, derived-excluded 10 ✓,
 * restore-safety N/A (folds), verified-restore 30 ✓, no staleness cap,
 * unknown penalty 6 (~32% UNKNOWN) → 94. RTO 4m32s.
 */
function buildFixture94(Server $server): array
{
    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'rto_seconds' => 272, // 4m32s
    ]);

    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'unknown_size_bytes' => 62_000_000_000, // ~62 GB
        'total_size_bytes' => 193_750_000_000,   // ~194 GB (32% unknown)
    ]);

    $score = RecoveryScore::factory()->create([
        'server_id' => $server->id,
        'verification_run_id' => $run->id,
        'backup_completed_score' => 20,
        'db_dump_integrity_score' => 20,
        'persistent_volumes_score' => 20,
        'derived_excluded_score' => 10,
        'restore_safety_score' => null, // N/A — folds into verified_restore
        'verified_restore_score' => 30,
        'staleness_capped' => false,
        'unknown_data_penalty' => 6,
        'total' => 94,
    ]);

    return ['score' => $score, 'run' => $run, 'plan' => $plan];
}

/**
 * Build the §5 41/100 fixture.
 *
 * backup 20 ✓, DB 0 ✗, persistent 20 ✓, derived-excluded 10 ✓,
 * restore-safety 0 ✗, verified-restore 0 ✗ (never run) → 50,
 * staleness cap min(50, 50) = 50, unknown penalty 9 (62 GB ≈ 48%) → 41.
 */
function buildFixture41(Server $server): array
{
    $run = VerificationRun::factory()->create([
        'server_id' => $server->id,
        'rto_seconds' => null,
    ]);

    $plan = BackupPlan::factory()->create([
        'server_id' => $server->id,
        'unknown_size_bytes' => 62_000_000_000,
        'total_size_bytes' => 130_000_000_000, // ~48% unknown
    ]);

    $score = RecoveryScore::factory()->create([
        'server_id' => $server->id,
        'verification_run_id' => $run->id,
        'backup_completed_score' => 20,
        'db_dump_integrity_score' => 0,
        'persistent_volumes_score' => 20,
        'derived_excluded_score' => 10,
        'restore_safety_score' => 0,
        'verified_restore_score' => 0,
        'staleness_capped' => true,
        'unknown_data_penalty' => 9,
        'total' => 41,
    ]);

    return ['score' => $score, 'run' => $run, 'plan' => $plan];
}

it('renders the 94/100 fixture total out of 100', function (): void {
    ['score' => $score, 'plan' => $plan] = buildFixture94($this->server);

    $view = $this->blade('<x-recovery-score-card :score="$score" :plan="$plan" />', [
        'score' => $score,
        'plan' => $plan,
    ]);

    $view->assertSee('94');
    $view->assertSee('/100');
});

it('renders the 41/100 fixture total out of 100', function (): void {
    ['score' => $score, 'plan' => $plan] = buildFixture41($this->server);

    $view = $this->blade('<x-recovery-score-card :score="$score" :plan="$plan" />', [
        'score' => $score,
        'plan' => $plan,
    ]);

    $view->assertSee('41');
    $view->assertSee('/100');
});

it('renders correct pass/fail/N/A state per row on the 94 fixture', function (): void {
    ['score' => $score, 'plan' => $plan] = buildFixture94($this->server);

    $view = $this->blade('<x-recovery-score-card :score="$score" :plan="$plan" />', [
        'score' => $score,
        'plan' => $plan,
    ]);

    $view->assertSeeInOrder(['Backup completed', 'Pass']);
    $view->assertSeeInOrder(['DB dump integrity', 'Pass']);
    $view->assertSeeInOrder(['Persistent volumes backed up', 'Pass']);
    $view->assertSeeInOrder(['Derived data correctly excluded', 'Pass']);
    $view->assertSeeInOrder(['Restore-safety procedure verified', 'N/A']);
    $view->assertSeeInOrder(['Verified restore test passed', 'Pass']);
});

it('renders correct pass/fail state per row on the 41 fixture', function (): void {
    ['score' => $score, 'plan' => $plan] = buildFixture41($this->server);

    $view = $this->blade('<x-recovery-score-card :score="$score" :plan="$plan" />', [
        'score' => $score,
        'plan' => $plan,
    ]);

    $view->assertSeeInOrder(['Backup completed', 'Pass']);
    $view->assertSeeInOrder(['DB dump integrity', 'Fail']);
    $view->assertSeeInOrder(['Persistent volumes backed up', 'Pass']);
    $view->assertSeeInOrder(['Derived data correctly excluded', 'Pass']);
    $view->assertSeeInOrder(['Restore-safety procedure verified', 'Fail']);
    $view->assertSeeInOrder(['Verified restore test passed', 'Fail']);
});

it('renders unknown-data explanation on the 94 fixture with plan', function (): void {
    ['score' => $score, 'plan' => $plan] = buildFixture94($this->server);

    $view = $this->blade('<x-recovery-score-card :score="$score" :plan="$plan" />', [
        'score' => $score,
        'plan' => $plan,
    ]);

    $view->assertSee('unknown data');
    $view->assertSee('−6');
});

it('renders unknown-data explanation on the 41 fixture with plan', function (): void {
    ['score' => $score, 'plan' => $plan] = buildFixture41($this->server);

    $view = $this->blade('<x-recovery-score-card :score="$score" :plan="$plan" />', [
        'score' => $score,
        'plan' => $plan,
    ]);

    $view->assertSee('unknown data');
    $view->assertSee('−9');
});

it('renders staleness-cap explanation on the 41 fixture', function (): void {
    ['score' => $score, 'plan' => $plan] = buildFixture41($this->server);

    $view = $this->blade('<x-recovery-score-card :score="$score" :plan="$plan" />', [
        'score' => $score,
        'plan' => $plan,
    ]);

    $view->assertSee('Capped at 50');
    $view->assertSee('restore not verified');
});

it('does not render staleness-cap explanation on the 94 fixture', function (): void {
    ['score' => $score, 'plan' => $plan] = buildFixture94($this->server);

    $view = $this->blade('<x-recovery-score-card :score="$score" :plan="$plan" />', [
        'score' => $score,
        'plan' => $plan,
    ]);

    $view->assertDontSee('Capped at 50');
});

it('renders RTO from the linked run on the 94 fixture', function (): void {
    ['score' => $score, 'plan' => $plan] = buildFixture94($this->server);

    $view = $this->blade('<x-recovery-score-card :score="$score" :plan="$plan" />', [
        'score' => $score,
        'plan' => $plan,
    ]);

    $view->assertSee('RTO');
    $view->assertSee('4m32s');
});

it('does not render RTO when rto_seconds is null', function (): void {
    ['score' => $score, 'plan' => $plan] = buildFixture41($this->server);

    $view = $this->blade('<x-recovery-score-card :score="$score" :plan="$plan" />', [
        'score' => $score,
        'plan' => $plan,
    ]);

    $view->assertDontSee('RTO');
});

it('renders unknown-data explanation without byte value when plan is not provided', function (): void {
    ['score' => $score] = buildFixture94($this->server);

    $view = $this->blade('<x-recovery-score-card :score="$score" />', [
        'score' => $score,
    ]);

    $view->assertSee('−6');
    $view->assertDontSee('unknown data');
});

it('renders all six component labels', function (): void {
    ['score' => $score, 'plan' => $plan] = buildFixture94($this->server);

    $view = $this->blade('<x-recovery-score-card :score="$score" :plan="$plan" />', [
        'score' => $score,
        'plan' => $plan,
    ]);

    $view->assertSee('Backup completed');
    $view->assertSee('DB dump integrity');
    $view->assertSee('Persistent volumes backed up');
    $view->assertSee('Derived data correctly excluded');
    $view->assertSee('Restore-safety procedure verified');
    $view->assertSee('Verified restore test passed');
});

it('renders the calculated-at line when calculated_at is set', function (): void {
    ['score' => $score, 'plan' => $plan] = buildFixture94($this->server);

    $view = $this->blade('<x-recovery-score-card :score="$score" :plan="$plan" />', [
        'score' => $score,
        'plan' => $plan,
    ]);

    $view->assertSee('Calculated');
    $view->assertSee($score->calculated_at->diffForHumans());
});

it('does not render the calculated-at line when calculated_at is null', function (): void {
    ['score' => $score, 'plan' => $plan] = buildFixture94($this->server);
    $score->update(['calculated_at' => null]);

    $view = $this->blade('<x-recovery-score-card :score="$score" :plan="$plan" />', [
        'score' => $score->fresh(),
        'plan' => $plan,
    ]);

    $view->assertDontSee('Calculated');
});

it('renders a Details summary and each detail line for a failing component with details', function (): void {
    ['score' => $score, 'plan' => $plan] = buildFixture41($this->server);

    $details = ['db_dump_integrity_score' => ['first detail line', 'second detail line']];

    $view = $this->blade('<x-recovery-score-card :score="$score" :plan="$plan" :details="$details" />', [
        'score' => $score,
        'plan' => $plan,
        'details' => $details,
    ]);

    $view->assertSee('Details');
    $view->assertSee('first detail line');
    $view->assertSee('second detail line');
});

it('renders no Details summary for a passing component', function (): void {
    ['score' => $score, 'plan' => $plan] = buildFixture41($this->server);

    $details = ['backup_completed_score' => ['should not render']];

    $view = $this->blade('<x-recovery-score-card :score="$score" :plan="$plan" :details="$details" />', [
        'score' => $score,
        'plan' => $plan,
        'details' => $details,
    ]);

    $view->assertDontSee('should not render');
    $view->assertDontSee('Details');
});

it('renders no Details summary when the details list is empty', function (): void {
    ['score' => $score, 'plan' => $plan] = buildFixture41($this->server);

    $details = ['db_dump_integrity_score' => []];

    $view = $this->blade('<x-recovery-score-card :score="$score" :plan="$plan" :details="$details" />', [
        'score' => $score,
        'plan' => $plan,
        'details' => $details,
    ]);

    $view->assertDontSee('Details');
});

it('renders the details element with the open attribute when the column is in openDetails', function (): void {
    ['score' => $score, 'plan' => $plan] = buildFixture41($this->server);

    $details = ['db_dump_integrity_score' => ['first detail line']];

    $view = $this->blade('<x-recovery-score-card :score="$score" :plan="$plan" :details="$details" :open-details="$openDetails" />', [
        'score' => $score,
        'plan' => $plan,
        'details' => $details,
        'openDetails' => ['db_dump_integrity_score'],
    ]);

    $view->assertSeeHtml(' open ');
});

it('does not render the open attribute on details when the column is not in openDetails', function (): void {
    ['score' => $score, 'plan' => $plan] = buildFixture41($this->server);

    $details = ['db_dump_integrity_score' => ['first detail line']];

    $view = $this->blade('<x-recovery-score-card :score="$score" :plan="$plan" :details="$details" />', [
        'score' => $score,
        'plan' => $plan,
        'details' => $details,
    ]);

    $view->assertDontSeeHtml(' open ');
});
