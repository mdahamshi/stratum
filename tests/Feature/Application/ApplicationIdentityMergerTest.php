<?php

use App\Models\Application;
use App\Models\ApplicationIdentityProposal;
use App\Models\Server;
use App\Models\StorageItem;
use App\Services\StorageDiscovery\ApplicationIdentityMerger;

it('confirm moves storage items and deletes the new application while preserving the candidate', function (): void {
    $server = Server::factory()->create();

    // Create the candidate application (existing)
    $candidate = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'myapp-old',
        'slug' => 'myapp-old',
        'name' => 'myapp-old',
        'image' => 'myapp:v1',
        'compose_project' => 'myproject',
        'compose_service' => 'web',
        'compose_container_number' => 1,
        'identity_key' => 'key-123',
    ]);

    // Create the new application (created during ambiguous discovery)
    $newApp = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'myapp-new',
        'slug' => 'myapp-new',
        'name' => 'myapp-new',
        'image' => 'myapp:v2',
        'compose_project' => 'myproject',
        'compose_service' => 'web',
        'compose_container_number' => 2,
        'identity_key' => 'key-456',
        'metadata' => ['labels' => ['com.stratum.application' => 'key-456']],
        'runtime_env' => ['ENV_VAR' => 'new-value'],
        'compose_working_dir' => '/new/path',
        'compose_config_files' => ['docker-compose.yml'],
    ]);

    // Create storage items for the new application
    $storageItem1 = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $newApp->id,
        'mount_path' => '/data',
        'name' => 'data',
    ]);
    $storageItem2 = StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $newApp->id,
        'mount_path' => '/config',
        'name' => 'config',
    ]);

    // Create a pending proposal
    $proposal = ApplicationIdentityProposal::factory()->create([
        'server_id' => $server->id,
        'application_id' => $newApp->id,
        'candidate_application_ids' => [$candidate->id],
        'status' => 'pending',
        'resolved_at' => null,
    ]);

    $merger = new ApplicationIdentityMerger;
    $result = $merger->confirm($proposal, $candidate->id);

    // The candidate should be returned and updated with new application's facts
    expect($result->id)->toBe($candidate->id)
        ->and($result->container_name)->toBe('myapp-new')
        ->and($result->slug)->toBe('myapp-new')
        ->and($result->name)->toBe('myapp-new')
        ->and($result->image)->toBe('myapp:v2')
        ->and($result->metadata['labels']['com.stratum.application'])->toBe('key-456')
        ->and($result->runtime_env)->toBe(['ENV_VAR' => 'new-value'])
        ->and($result->compose_working_dir)->toBe('/new/path')
        ->and($result->compose_config_files)->toBe(['docker-compose.yml'])
        ->and($result->identity_key)->toBe('key-456');

    // Storage items should be repointed to the candidate
    expect($storageItem1->fresh()->application_id)->toBe($candidate->id)
        ->and($storageItem2->fresh()->application_id)->toBe($candidate->id);

    // The new application should be deleted
    expect(Application::find($newApp->id))->toBeNull();

    // Proposal should be resolved
    expect($proposal->fresh()->status)->toBe('confirmed')
        ->and($proposal->fresh()->resolved_at)->not()->toBeNull();
});

it('reject keeps both applications and resolves the proposal', function (): void {
    $server = Server::factory()->create();

    // Create the candidate application (existing)
    $candidate = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'myapp-old',
        'slug' => 'myapp-old',
        'name' => 'myapp-old',
        'image' => 'myapp:v1',
    ]);

    // Create the new application (created during ambiguous discovery)
    $newApp = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'myapp-new',
        'slug' => 'myapp-new',
        'name' => 'myapp-new',
        'image' => 'myapp:v2',
    ]);

    // Create storage items for the new application
    StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $newApp->id,
        'mount_path' => '/data',
        'name' => 'data',
    ]);

    // Create a pending proposal
    $proposal = ApplicationIdentityProposal::factory()->create([
        'server_id' => $server->id,
        'application_id' => $newApp->id,
        'candidate_application_ids' => [$candidate->id],
        'status' => 'pending',
        'resolved_at' => null,
    ]);

    $merger = new ApplicationIdentityMerger;
    $merger->reject($proposal);

    // Both applications should still exist
    expect(Application::find($candidate->id))->not()->toBeNull()
        ->and(Application::find($newApp->id))->not()->toBeNull();

    // Storage items should remain on the new application
    expect(StorageItem::where('application_id', $newApp->id)->count())->toBe(1);

    // Proposal should be resolved as rejected
    expect($proposal->fresh()->status)->toBe('rejected')
        ->and($proposal->fresh()->resolved_at)->not()->toBeNull();
});

it('confirm throws when proposal is not pending', function (): void {
    $server = Server::factory()->create();
    $candidate = Application::factory()->create(['server_id' => $server->id]);
    $newApp = Application::factory()->create(['server_id' => $server->id]);

    $proposal = ApplicationIdentityProposal::factory()->confirmed()->create([
        'server_id' => $server->id,
        'application_id' => $newApp->id,
        'candidate_application_ids' => [$candidate->id],
    ]);

    $merger = new ApplicationIdentityMerger;

    expect(fn () => $merger->confirm($proposal, $candidate->id))
        ->toThrow(InvalidArgumentException::class, 'Proposal is not pending.');
});

it('reject throws when proposal is not pending', function (): void {
    $server = Server::factory()->create();
    $candidate = Application::factory()->create(['server_id' => $server->id]);
    $newApp = Application::factory()->create(['server_id' => $server->id]);

    $proposal = ApplicationIdentityProposal::factory()->rejected()->create([
        'server_id' => $server->id,
        'application_id' => $newApp->id,
        'candidate_application_ids' => [$candidate->id],
    ]);

    $merger = new ApplicationIdentityMerger;

    expect(fn () => $merger->reject($proposal))
        ->toThrow(InvalidArgumentException::class, 'Proposal is not pending.');
});

it('confirm throws when candidate id is not in the proposal', function (): void {
    $server = Server::factory()->create();
    $candidate = Application::factory()->create(['server_id' => $server->id]);
    $otherApp = Application::factory()->create(['server_id' => $server->id]);
    $newApp = Application::factory()->create(['server_id' => $server->id]);

    $proposal = ApplicationIdentityProposal::factory()->create([
        'server_id' => $server->id,
        'application_id' => $newApp->id,
        'candidate_application_ids' => [$candidate->id],
        'status' => 'pending',
    ]);

    $merger = new ApplicationIdentityMerger;

    expect(fn () => $merger->confirm($proposal, $otherApp->id))
        ->toThrow(InvalidArgumentException::class, 'Candidate ID is not in the proposal\'s candidate list.');
});

it('confirm throws when candidate belongs to a different server', function (): void {
    $server1 = Server::factory()->create();
    $server2 = Server::factory()->create();
    $candidate = Application::factory()->create(['server_id' => $server2->id]); // Different server!
    $newApp = Application::factory()->create(['server_id' => $server1->id]);

    $proposal = ApplicationIdentityProposal::factory()->create([
        'server_id' => $server1->id,
        'application_id' => $newApp->id,
        'candidate_application_ids' => [$candidate->id],
        'status' => 'pending',
    ]);

    $merger = new ApplicationIdentityMerger;

    expect(fn () => $merger->confirm($proposal, $candidate->id))
        ->toThrow(InvalidArgumentException::class, 'Candidate belongs to a different server.');
});

it('confirm preserves candidate name_override while updating computed name', function (): void {
    $server = Server::factory()->create();

    // Create the candidate with a name_override
    $candidate = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'myapp-old',
        'slug' => 'myapp-old',
        'name' => 'myapp-old',
        'image' => 'myapp:v1',
        'name_override' => 'Custom Name',
    ]);

    // Create the new application with a different computed name
    $newApp = Application::factory()->create([
        'server_id' => $server->id,
        'container_name' => 'myapp-new',
        'slug' => 'myapp-new',
        'name' => 'myapp-new',
        'image' => 'myapp:v2',
    ]);

    // Create a pending proposal
    $proposal = ApplicationIdentityProposal::factory()->create([
        'server_id' => $server->id,
        'application_id' => $newApp->id,
        'candidate_application_ids' => [$candidate->id],
        'status' => 'pending',
    ]);

    $merger = new ApplicationIdentityMerger;
    $result = $merger->confirm($proposal, $candidate->id);

    // The candidate's ID should be preserved
    expect($result->id)->toBe($candidate->id);

    // The candidate should have the new application's computed facts
    expect($result->container_name)->toBe('myapp-new')
        ->and($result->name)->toBe('myapp-new')
        ->and($result->image)->toBe('myapp:v2');

    // The name_override should be preserved (not overwritten by the merger)
    expect($result->name_override)->toBe('Custom Name');

    // displayName() should return the name_override
    expect($result->displayName())->toBe('Custom Name');

    // The candidate's computed name should be the new application's name
    expect($result->name)->toBe('myapp-new');
});

it('confirm merges storage items when candidate already has same mount_path', function (): void {
    $server = Server::factory()->create();

    $candidate = Application::factory()->create([
        'server_id' => $server->id,
    ]);

    $newApp = Application::factory()->create([
        'server_id' => $server->id,
    ]);

    StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $candidate->id,
        'mount_path' => '/data',
        'name' => 'old-data',
        'size_bytes' => 50,
    ]);

    StorageItem::factory()->create([
        'server_id' => $server->id,
        'application_id' => $newApp->id,
        'mount_path' => '/data',
        'name' => 'new-data',
        'size_bytes' => 123,
        'cache_dir_hits' => ['/cache'],
    ]);

    $proposal = ApplicationIdentityProposal::factory()->create([
        'server_id' => $server->id,
        'application_id' => $newApp->id,
        'candidate_application_ids' => [$candidate->id],
        'status' => 'pending',
    ]);

    $merger = new ApplicationIdentityMerger;
    $merger->confirm($proposal, $candidate->id);

    $items = StorageItem::query()
        ->where('application_id', $candidate->id)
        ->where('mount_path', '/data')
        ->get();

    expect($items)->toHaveCount(1)
        ->and($items->first()->size_bytes)->toBe(123)
        ->and($items->first()->cache_dir_hits)->toBe(['/cache'])
        ->and(Application::find($newApp->id))->toBeNull();
});
