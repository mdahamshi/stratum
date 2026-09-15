<?php

namespace App\Providers;

use App\Contracts\ServerExecutor;
use App\Models\Alert;
use App\Models\Application;
use App\Models\Backup;
use App\Models\BackupDestination;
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
use App\Models\UserSshKey;
use App\Models\VerificationRun;
use App\Policies\AlertPolicy;
use App\Policies\ApplicationPolicy;
use App\Policies\BackupDestinationPolicy;
use App\Policies\BackupPlanItemPolicy;
use App\Policies\BackupPlanPolicy;
use App\Policies\BackupPolicy;
use App\Policies\ClassificationPolicy;
use App\Policies\DiskLayoutAdvisoryPolicy;
use App\Policies\HostFactPolicy;
use App\Policies\RecoveryScorePolicy;
use App\Policies\RestorePolicy;
use App\Policies\ServerPolicy;
use App\Policies\StorageItemPolicy;
use App\Policies\UserClassificationCorrectionPolicy;
use App\Policies\UserSshKeyPolicy;
use App\Policies\VerificationRunPolicy;
use App\Services\Classification\CuratedRuleMatcher;
use App\Services\SshConnection;
use App\Services\SshKeyGenerator;
use App\Services\SshServerExecutor;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use Livewire\Mechanisms\HandleRequests\RequireLivewireHeaders;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Singleton so the executor shares one connection cache per request/job,
        // letting repeat execute() calls reuse an authenticated SSH session.
        $this->app->singleton(SshServerExecutor::class);

        $this->app->alias(SshServerExecutor::class, ServerExecutor::class);

        // Singleton so key generation is cheap to inject anywhere (and its
        // Ed25519 curve/format machinery is loaded once per request/job).
        $this->app->singleton(SshKeyGenerator::class);

        // Feed the curated CONFIDENT rule table (config/classification_rules.php)
        // into the matcher so it stays a pure lookup that's DB-less testable.
        $this->app->bind(CuratedRuleMatcher::class, fn (): CuratedRuleMatcher => new CuratedRuleMatcher(
            (array) config('classification_rules', []),
        ));

        // Feed the configured (env-overridable) SSH timeout into the transport.
        $this->app->bind(SshConnection::class, fn (): SshConnection => new SshConnection(
            (int) config('ssh.timeout', 30),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();

        $this->registerPolicies();

        $this->configureLivewireUpdateThrottle();

        // Safety net: close any cached SSH connections when an HTTP request
        // (or console command) finishes. Queue workers don't fire `terminating`
        // between jobs, so long-running jobs must call disconnectAll() explicitly
        // — this listener never serves as their cleanup mechanism.
        app()->terminating(function (): void {
            app(SshServerExecutor::class)->disconnectAll();
        });
    }

    /**
     * Configure rate limiting for Livewire's update endpoint.
     */
    private function configureLivewireUpdateThrottle(): void
    {
        RateLimiter::for('livewire-update', function (Request $request) {
            $user = $request->user();
            $key = $user ? $user->getAuthIdentifier() : 'guest';
            $key .= '|'.$request->ip();

            return Limit::perMinute(60)->by($key);
        });

        app(HandleRequests::class)->setUpdateRoute(function ($handle, $path) {
            return Route::post($path, $handle)
                ->middleware(['web', RequireLivewireHeaders::class, 'throttle:livewire-update'])
                ->name('livewire.update');
        });
    }

    /**
     * Register authorization policies. Ownership is either direct (Server via its
     * user_id, UserClassificationCorrection via its own user_id) or transitive
     * through the owning Server — see docs/ui-foundations.md §authorization.
     */
    protected function registerPolicies(): void
    {
        Gate::policy(Server::class, ServerPolicy::class);
        Gate::policy(HostFact::class, HostFactPolicy::class);
        Gate::policy(Application::class, ApplicationPolicy::class);
        Gate::policy(StorageItem::class, StorageItemPolicy::class);
        Gate::policy(Classification::class, ClassificationPolicy::class);
        Gate::policy(BackupPlan::class, BackupPlanPolicy::class);
        Gate::policy(BackupPlanItem::class, BackupPlanItemPolicy::class);
        Gate::policy(Backup::class, BackupPolicy::class);
        Gate::policy(BackupDestination::class, BackupDestinationPolicy::class);
        Gate::policy(Restore::class, RestorePolicy::class);
        Gate::policy(Alert::class, AlertPolicy::class);
        Gate::policy(VerificationRun::class, VerificationRunPolicy::class);
        Gate::policy(RecoveryScore::class, RecoveryScorePolicy::class);
        Gate::policy(DiskLayoutAdvisory::class, DiskLayoutAdvisoryPolicy::class);
        Gate::policy(UserClassificationCorrection::class, UserClassificationCorrectionPolicy::class);
        Gate::policy(UserSshKey::class, UserSshKeyPolicy::class);
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
