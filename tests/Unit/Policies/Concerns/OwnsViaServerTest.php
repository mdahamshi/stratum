<?php

use App\Models\Server;
use App\Models\User;
use App\Policies\Concerns\OwnsViaServer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

/**
 * Minimal server-owned policy: the trait supplies view/update/delete, the
 * concrete class only resolves which Server owns the model.
 */
function ownsviaserverPolicyFor(?Server $server): object
{
    return new class($server)
    {
        use OwnsViaServer;

        public function __construct(private readonly ?Server $server) {}

        protected function serverOf(Model $model): ?Server
        {
            return $this->server;
        }
    };
}

/**
 * Minimal directly-owned policy: the model carries its own user_id, so the
 * ownerIdOf() variant hook is used instead of serverOf().
 */
function ownsviaserverDirectPolicy(): object
{
    return new class
    {
        use OwnsViaServer;

        protected function ownerIdOf(Model $model): ?int
        {
            $userId = $model->getAttribute('user_id');

            return $userId === null ? null : (int) $userId;
        }
    };
}

it('grants the whole triad to the owning server\'s user and denies others', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $owner->id]);
    $policy = ownsviaserverPolicyFor($server);

    expect($policy->view($owner, $server))->toBeTrue()
        ->and($policy->update($owner, $server))->toBeTrue()
        ->and($policy->delete($owner, $server))->toBeTrue()
        ->and($policy->view($other, $server))->toBeFalse()
        ->and($policy->update($other, $server))->toBeFalse()
        ->and($policy->delete($other, $server))->toBeFalse();
});

it('denies every verb when the model has no reachable owning server', function (): void {
    $owner = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $owner->id]);
    $policy = ownsviaserverPolicyFor(null);

    expect($policy->view($owner, $server))->toBeFalse()
        ->and($policy->update($owner, $server))->toBeFalse()
        ->and($policy->delete($owner, $server))->toBeFalse();
});

it('uses the ownerIdOf hook for directly-owned models', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $owner->id]);
    $policy = ownsviaserverDirectPolicy();

    expect($policy->view($owner, $server))->toBeTrue()
        ->and($policy->update($owner, $server))->toBeTrue()
        ->and($policy->delete($owner, $server))->toBeTrue()
        ->and($policy->view($other, $server))->toBeFalse()
        ->and($policy->update($other, $server))->toBeFalse()
        ->and($policy->delete($other, $server))->toBeFalse();
});
