<?php

use App\Models\Application;
use App\Models\Classification;
use App\Models\Server;
use App\Models\StorageItem;
use App\Services\Verification\RestoreTestSubjectSelector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->server = Server::factory()->create();
});

it('returns every PERSISTENT application in largest-item order', function (): void {
    $appA = Application::factory()->create(['server_id' => $this->server->id, 'image' => 'img-a']);
    $appB = Application::factory()->create(['server_id' => $this->server->id, 'image' => 'img-b']);

    $itemA = StorageItem::factory()->forApplication($appA, 'a_data', '/data')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 100]);
    $itemB = StorageItem::factory()->forApplication($appB, 'b_data', '/data')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 200]);

    Classification::factory()->persistent()->create(['storage_item_id' => $itemA->id]);
    Classification::factory()->persistent()->create(['storage_item_id' => $itemB->id]);

    $result = (new RestoreTestSubjectSelector)->select($this->server);

    expect($result->pluck('id')->all())->toBe([$appB->id, $appA->id]);
});

it('deduplicates an application with multiple PERSISTENT items', function (): void {
    $app = Application::factory()->create(['server_id' => $this->server->id, 'image' => 'img']);

    $item1 = StorageItem::factory()->forApplication($app, 'data1', '/data1')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 100]);
    $item2 = StorageItem::factory()->forApplication($app, 'data2', '/data2')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 50]);

    Classification::factory()->persistent()->create(['storage_item_id' => $item1->id]);
    Classification::factory()->persistent()->create(['storage_item_id' => $item2->id]);

    $result = (new RestoreTestSubjectSelector)->select($this->server);

    expect($result)->toHaveCount(1);
    expect($result->first()->id)->toBe($app->id);
});

it('excludes non-PERSISTENT items', function (): void {
    $persistentApp = Application::factory()->create(['server_id' => $this->server->id, 'image' => 'img-p']);
    $derivedApp = Application::factory()->create(['server_id' => $this->server->id, 'image' => 'img-d']);

    $persistentItem = StorageItem::factory()->forApplication($persistentApp, 'pdata', '/data')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 100]);
    $derivedItem = StorageItem::factory()->forApplication($derivedApp, 'ddata', '/data')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 200]);

    Classification::factory()->persistent()->create(['storage_item_id' => $persistentItem->id]);
    Classification::factory()->derived()->create(['storage_item_id' => $derivedItem->id]);

    $result = (new RestoreTestSubjectSelector)->select($this->server);

    expect($result->pluck('id')->all())->toBe([$persistentApp->id]);
});

it('falls back to the first application with an image when no PERSISTENT application exists', function (): void {
    $app = Application::factory()->create(['server_id' => $this->server->id, 'image' => 'img']);

    $result = (new RestoreTestSubjectSelector)->select($this->server);

    expect($result)->toHaveCount(1);
    expect($result->first()->id)->toBe($app->id);
});

it('ranks an application by its largest PERSISTENT item when it owns several', function (): void {
    $appA = Application::factory()->create(['server_id' => $this->server->id, 'image' => 'img-a']);
    $appB = Application::factory()->create(['server_id' => $this->server->id, 'image' => 'img-b']);

    $itemA1 = StorageItem::factory()->forApplication($appA, 'a_small', '/a_small')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 50]);
    $itemA2 = StorageItem::factory()->forApplication($appA, 'a_large', '/a_large')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 200]);
    $itemB = StorageItem::factory()->forApplication($appB, 'b_mid', '/b_mid')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 100]);

    Classification::factory()->persistent()->create(['storage_item_id' => $itemA1->id]);
    Classification::factory()->persistent()->create(['storage_item_id' => $itemA2->id]);
    Classification::factory()->persistent()->create(['storage_item_id' => $itemB->id]);

    $result = (new RestoreTestSubjectSelector)->select($this->server);

    expect($result->pluck('id')->all())->toBe([$appA->id, $appB->id]);
});

it('counts a null size_bytes as 0 when ranking', function (): void {
    $appA = Application::factory()->create(['server_id' => $this->server->id, 'image' => 'img-a']);
    $appB = Application::factory()->create(['server_id' => $this->server->id, 'image' => 'img-b']);

    $itemA = StorageItem::factory()->forApplication($appA, 'a_null', '/a_null')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => null]);
    $itemB = StorageItem::factory()->forApplication($appB, 'b_small', '/b_small')
        ->asDockerVolume()
        ->create(['server_id' => $this->server->id, 'size_bytes' => 50]);

    Classification::factory()->persistent()->create(['storage_item_id' => $itemA->id]);
    Classification::factory()->persistent()->create(['storage_item_id' => $itemB->id]);

    $result = (new RestoreTestSubjectSelector)->select($this->server);

    expect($result->pluck('id')->all())->toBe([$appB->id, $appA->id]);
});
