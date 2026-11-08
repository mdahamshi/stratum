<?php

namespace Tests\Feature\Verification;

use App\Enums\RestoreTestFailureClass;
use App\Enums\VerificationRunApplicationStatus;
use App\Enums\VerificationRunStatus;
use App\Models\Server;
use App\Models\VerificationRun;
use App\Models\VerificationRunApplication;
use App\Models\VerificationRunStack;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VerificationRunStackTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_stack_with_children_links_them(): void
    {
        $server = Server::factory()->create();

        $run = VerificationRun::factory()->create([
            'server_id' => $server->id,
            'status' => VerificationRunStatus::PASSED,
        ]);

        $stack = VerificationRunStack::create([
            'verification_run_id' => $run->id,
            'stack_key' => 'myapp'."\0".'/opt/myapp',
            'display_name' => 'myapp',
            'status' => VerificationRunApplicationStatus::PASSED,
        ]);

        $child1 = VerificationRunApplication::create([
            'verification_run_id' => $run->id,
            'verification_run_stack_id' => $stack->id,
            'application_id' => null,
            'application_name' => 'web',
            'status' => VerificationRunApplicationStatus::PASSED,
        ]);

        $child2 = VerificationRunApplication::create([
            'verification_run_id' => $run->id,
            'verification_run_stack_id' => $stack->id,
            'application_id' => null,
            'application_name' => 'db',
            'status' => VerificationRunApplicationStatus::PASSED,
        ]);

        expect($run->stacks()->count())->toBe(1)
            ->and($stack->applications()->count())->toBe(2)
            ->and($child1->stack?->id)->toBe($stack->id)
            ->and($child2->stack?->id)->toBe($stack->id);
    }

    public function test_a_standalone_application_has_a_null_stack_id(): void
    {
        $server = Server::factory()->create();

        $run = VerificationRun::factory()->create([
            'server_id' => $server->id,
        ]);

        $row = VerificationRunApplication::create([
            'verification_run_id' => $run->id,
            'verification_run_stack_id' => null,
            'application_id' => null,
            'application_name' => 'standalone-app',
        ]);

        $row->refresh();

        expect($row->verification_run_stack_id)->toBeNull()
            ->and($row->stack)->toBeNull();
    }

    public function test_the_stack_casts_status_failure_class_and_timestamps(): void
    {
        $server = Server::factory()->create();

        $run = VerificationRun::factory()->create([
            'server_id' => $server->id,
        ]);

        $stack = VerificationRunStack::create([
            'verification_run_id' => $run->id,
            'stack_key' => 'stack-key',
            'display_name' => 'Stack',
            'status' => VerificationRunApplicationStatus::FAILED,
            'health_check' => 'unhealthy',
            'rto_seconds' => 42,
            'error' => 'boom',
            'failure_class' => RestoreTestFailureClass::Connect,
            'started_at' => now()->subMinutes(2),
            'completed_at' => now(),
        ]);

        $stack->refresh();

        expect($stack->status)->toBeInstanceOf(VerificationRunApplicationStatus::class)
            ->and($stack->status)->toBe(VerificationRunApplicationStatus::FAILED)
            ->and($stack->failure_class)->toBeInstanceOf(RestoreTestFailureClass::class)
            ->and($stack->failure_class)->toBe(RestoreTestFailureClass::Connect)
            ->and($stack->rto_seconds)->toBe(42)
            ->and($stack->started_at)->not->toBeNull()
            ->and($stack->completed_at)->not->toBeNull();
    }

    public function test_deleting_a_stack_nulls_its_childrens_stack_id(): void
    {
        $server = Server::factory()->create();

        $run = VerificationRun::factory()->create([
            'server_id' => $server->id,
        ]);

        $stack = VerificationRunStack::create([
            'verification_run_id' => $run->id,
            'stack_key' => 'stack-key',
            'display_name' => 'Stack',
            'status' => VerificationRunApplicationStatus::PENDING,
        ]);

        $child = VerificationRunApplication::create([
            'verification_run_id' => $run->id,
            'verification_run_stack_id' => $stack->id,
            'application_id' => null,
            'application_name' => 'web',
        ]);

        $stack->delete();

        $child->refresh();

        expect($child->verification_run_stack_id)->toBeNull();
    }

    public function test_the_unique_pair_rejects_a_duplicate_stack(): void
    {
        $server = Server::factory()->create();

        $run = VerificationRun::factory()->create([
            'server_id' => $server->id,
        ]);

        VerificationRunStack::create([
            'verification_run_id' => $run->id,
            'stack_key' => 'dup-key',
            'display_name' => 'Stack',
            'status' => VerificationRunApplicationStatus::PENDING,
        ]);

        $this->expectException(QueryException::class);

        VerificationRunStack::create([
            'verification_run_id' => $run->id,
            'stack_key' => 'dup-key',
            'display_name' => 'Stack 2',
            'status' => VerificationRunApplicationStatus::PENDING,
        ]);
    }
}
