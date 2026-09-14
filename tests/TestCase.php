<?php

namespace Tests;

use App\Models\Alert;
use App\Models\Application;
use App\Models\Backup;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\Classification;
use App\Models\DiskLayoutAdvisory;
use App\Models\HostFact;
use App\Models\RecoveryScore;
use App\Models\Restore;
use App\Models\Server;
use App\Models\StorageItem;
use App\Models\UserClassificationCorrection;
use App\Models\VerificationRun;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }

    /**
     * Register an in-test-only HTTP route that authorizes `view` on a model by
     * key + id, so policy enforcement can be exercised end to end (403, not a
     * silent empty result) without shipping feature routes yet.
     */
    protected function registerAuthorizationProbe(): void
    {
        $models = [
            'server' => Server::class,
            'host-fact' => HostFact::class,
            'application' => Application::class,
            'storage-item' => StorageItem::class,
            'classification' => Classification::class,
            'backup-plan' => BackupPlan::class,
            'backup-plan-item' => BackupPlanItem::class,
            'backup' => Backup::class,
            'restore' => Restore::class,
            'verification-run' => VerificationRun::class,
            'recovery-score' => RecoveryScore::class,
            'disk-layout-advisory' => DiskLayoutAdvisory::class,
            'user-classification-correction' => UserClassificationCorrection::class,
            'alert' => Alert::class,
        ];

        Route::middleware('auth')->get('/__authz-probe/{model}/{id}', function (string $model, int $id) use ($models): string {
            $modelClass = $models[$model] ?? abort(404);

            Gate::authorize('view', $modelClass::query()->findOrFail($id));

            return 'ok';
        })->name('authz.probe');

        Route::getRoutes()->refreshNameLookups();
    }

    protected function actingUserForProbe(string $modelKey, int $id): string
    {
        return route('authz.probe', ['model' => $modelKey, 'id' => $id]);
    }
}
