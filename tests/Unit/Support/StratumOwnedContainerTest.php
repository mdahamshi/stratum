<?php

use App\Support\StratumOwnedContainer;

it('treats a container carrying the managed label as Stratum-owned', function (): void {
    expect(StratumOwnedContainer::isOwned(['com.stratum.managed' => 'verification'], 'myapp', null))->toBeTrue();
});

it('treats every Stratum scratch container name prefix as owned', function (string $name): void {
    expect(StratumOwnedContainer::isOwned([], $name, null))->toBeTrue();
})->with([
    'stratum-verify-1-2-app',
    'stratum-restore-test-abc',
    'stratum-restic-1-2',
    'stratum-dump-1-postgres',
    'stratum-deploy-pull-test-project-abc',
    'stratum-deploy-up-test-project-abc',
]);

it('treats a verification compose project prefix as owned', function (): void {
    expect(StratumOwnedContainer::isOwned([], 'app-1', 'stratum-verify-1-2-app'))->toBeTrue();
});

it('treats a normal container as not owned', function (): void {
    expect(StratumOwnedContainer::isOwned([], 'jellyfin', 'media'))->toBeFalse()
        ->and(StratumOwnedContainer::isOwned([], 'stratum-ish-app', null))->toBeFalse()
        ->and(StratumOwnedContainer::isOwned([], 'stratum-verify', null))->toBeFalse()
        ->and(StratumOwnedContainer::isOwned(['com.stratum.managed' => ''], 'jellyfin', null))->toBeFalse()
        ->and(StratumOwnedContainer::isOwned([], 'jellyfin', ''))->toBeFalse();
});
