<?php

use App\Models\BackupPlan;
use App\Models\Classification;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\User;
use App\Enums\DataNature;
use App\Enums\Tier;

test('guests are redirected to the login page', function () {
    $response = $this->get(route('dashboard'));
    $response->assertRedirect(route('login'));
});

test('authenticated users can visit the dashboard', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));
    $response->assertOk();
});

test('dashboard renders server count for user\'s servers', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    Server::factory()->count(3)->create(['user_id' => $user->id]);

    $response = $this->get(route('dashboard'));

    $response->assertSee((string) Server::where('user_id', $user->id)->count());
});

test('dashboard renders UNKNOWN-tier storage item count', function () {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);

    $storageItem = StorageItem::factory()->create(['server_id' => $server->id]);
    Classification::factory()->create([
        'storage_item_id' => $storageItem->id,
        'tier' => Tier::UNKNOWN->value,
        'data_nature' => DataNature::UNRESOLVED->value,
        'confidence' => 0,
    ]);

    $this->actingAs($user);

    $response = $this->get(route('dashboard'));

    $response->assertSee((string) StorageItem::whereHas('server', fn ($q) => $q->where('user_id', $user->id))
        ->whereHas('classifications', fn ($q) => $q->where('tier', Tier::UNKNOWN->value))
        ->distinct()
        ->count());
});

test('dashboard renders blocked plan count', function () {
    $user = User::factory()->create();
    $server = Server::factory()->create(['user_id' => $user->id]);
    $backupPlan = BackupPlan::factory()->create(['server_id' => $server->id, 'blocked_reason' => 'Unclassified items require review']);

    $this->actingAs($user);

    $response = $this->get(route('dashboard'));

    $response->assertSee((string) BackupPlan::whereHas('server', fn ($q) => $q->where('user_id', $user->id))
        ->whereNotNull('blocked_reason')
        ->count());
});