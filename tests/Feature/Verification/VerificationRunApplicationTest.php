<?php

namespace Tests\Feature\Verification;

use App\Enums\VerificationRunApplicationStatus;
use App\Enums\VerificationRunStatus;
use App\Models\Application;
use App\Models\Server;
use App\Models\VerificationRun;
use App\Models\VerificationRunApplication;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VerificationRunApplicationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_child_row_casts_its_status(): void
    {
        $server = Server::factory()->create();

        $run = VerificationRun::factory()->create([
            'server_id' => $server->id,
            'status' => VerificationRunStatus::PASSED,
        ]);

        $application = Application::factory()->create([
            'server_id' => $server->id,
        ]);

        $row = VerificationRunApplication::create([
            'verification_run_id' => $run->id,
            'application_id' => $application->id,
            'application_name' => $application->name,
            'status' => VerificationRunApplicationStatus::PASSED,
        ]);

        $row->refresh();

        expect($row->status)->toBeInstanceOf(VerificationRunApplicationStatus::class)
            ->and($row->status)->toBe(VerificationRunApplicationStatus::PASSED);

        // Schema default is applied and cast when status is omitted.
        $defaultRow = VerificationRunApplication::create([
            'verification_run_id' => $run->id,
            'application_id' => null,
            'application_name' => 'no-status-app',
        ]);

        $defaultRow->refresh();

        expect($defaultRow->status)->toBeInstanceOf(VerificationRunApplicationStatus::class)
            ->and($defaultRow->status)->toBe(VerificationRunApplicationStatus::PENDING)
            ->and($defaultRow->status->value)->toBe('pending');
    }

    public function test_deleting_the_run_cascades_its_children(): void
    {
        $server = Server::factory()->create();

        $run = VerificationRun::factory()->create([
            'server_id' => $server->id,
        ]);

        $application = Application::factory()->create([
            'server_id' => $server->id,
        ]);

        $child1 = VerificationRunApplication::create([
            'verification_run_id' => $run->id,
            'application_id' => $application->id,
            'application_name' => $application->name,
        ]);

        $child2 = VerificationRunApplication::create([
            'verification_run_id' => $run->id,
            'application_id' => null,
            'application_name' => 'second-app',
        ]);

        $this->assertDatabaseHas('verification_run_apps', ['id' => $child1->id]);
        $this->assertDatabaseHas('verification_run_apps', ['id' => $child2->id]);

        $run->delete();

        $this->assertDatabaseMissing('verification_run_apps', ['id' => $child1->id]);
        $this->assertDatabaseMissing('verification_run_apps', ['id' => $child2->id]);
    }

    public function test_deleting_the_application_nulls_application_id_while_keeping_application_name(): void
    {
        $server = Server::factory()->create();

        $run = VerificationRun::factory()->create([
            'server_id' => $server->id,
        ]);

        $application = Application::factory()->create([
            'server_id' => $server->id,
            'name' => 'my-app',
        ]);

        $row = VerificationRunApplication::create([
            'verification_run_id' => $run->id,
            'application_id' => $application->id,
            'application_name' => $application->name,
        ]);

        $application->delete();

        $row->refresh();

        expect($row->application_id)->toBeNull()
            ->and($row->application_name)->toBe('my-app');

        $this->assertDatabaseHas('verification_run_apps', [
            'id' => $row->id,
            'application_id' => null,
            'application_name' => 'my-app',
        ]);
    }

    public function test_the_unique_pair_rejects_a_duplicate(): void
    {
        $server = Server::factory()->create();

        $run = VerificationRun::factory()->create([
            'server_id' => $server->id,
        ]);

        $application = Application::factory()->create([
            'server_id' => $server->id,
        ]);

        VerificationRunApplication::create([
            'verification_run_id' => $run->id,
            'application_id' => $application->id,
            'application_name' => $application->name,
        ]);

        $this->expectException(QueryException::class);

        VerificationRunApplication::create([
            'verification_run_id' => $run->id,
            'application_id' => $application->id,
            'application_name' => $application->name,
        ]);
    }
}
