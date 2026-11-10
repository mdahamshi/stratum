<?php

namespace App\Providers;

use App\Contracts\ServerExecutor;
use App\Listeners\FailedListener;
use App\Listeners\LockoutListener;
use App\Listeners\LoginListener;
use App\Listeners\LogoutListener;
use App\Models\Alert;
use App\Models\Application;
use App\Models\Backup;
use App\Models\BackupDestination;
use App\Models\BackupPlan;
use App\Models\BackupPlanItem;
use App\Models\BackupRepository;
use App\Models\Classification;
use App\Models\DiskLayoutAdvisory;
use App\Models\HostFact;
use App\Models\RecoveryScore;
use App\Models\Report;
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
use App\Policies\BackupRepositoryPolicy;
use App\Policies\ClassificationPolicy;
use App\Policies\DiskLayoutAdvisoryPolicy;
use App\Policies\HostFactPolicy;
use App\Policies\RecoveryScorePolicy;
use App\Policies\ReportPolicy;
use App\Policies\RestorePolicy;
use App\Policies\ServerPolicy;
use App\Policies\StorageItemPolicy;
use App\Policies\UserClassificationCorrectionPolicy;
use App\Policies\UserSshKeyPolicy;
use App\Policies\VerificationRunPolicy;
use App\Services\Classification\CuratedRuleMatcher;
use App\Services\DuePlanScheduler;
use App\Services\Restore\ControlPlaneResticBrowser;
use App\Services\Restore\ResticProcessRunner;
use App\Services\Restore\SnapshotBrowser;
use App\Services\Restore\SymfonyResticProcessRunner;
use App\Services\Restore\TargetHostResticBrowser;
use App\Services\Shared\RootTree;
use App\Services\SshConnection;
use App\Services\SshKeyGenerator;
use App\Services\SshServerExecutor;
use App\Support\BackupQueueHealth;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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
        // Singleton so the due-plan scheduler is shared per request/job.
        $this->app->singleton(DuePlanScheduler::class);

        // Singleton so the executor shares one connection cache per request/job,
        // letting repeat execute() calls reuse an authenticated SSH session.
        $this->app->singleton(SshServerExecutor::class);

        $this->app->alias(SshServerExecutor::class, ServerExecutor::class);

        // RootTree is bound once and injected into all consumers. The factory
        // resolves ServerExecutor from the container (which is a singleton) so
        // every RootTree shares the same connection cache.
        $this->app->bind(RootTree::class, fn ($container): RootTree => new RootTree($container->make(ServerExecutor::class)));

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

        // Pre-dispatch probe for the backup queue. Bound to the SAME redis
        // connection the `redis-long` queue connection resolves (never a
        // hardcoded 'default'), so repointing the long queue at another redis
        // moves the probe with it instead of leaving it probing the wrong one.
        $this->app->bind(BackupQueueHealth::class, fn (): BackupQueueHealth => new BackupQueueHealth(
            $this->app->make(RedisFactory::class),
            (string) config('queue.connections.redis-long.connection', 'default'),
        ));

        // Restic process runner — control-plane seam for the local restic binary.
        $this->app->singleton(ResticProcessRunner::class, SymfonyResticProcessRunner::class);

        // Snapshot browser: 'target' uses the target-host Docker container path;
        // ANY other value (including 'control_plane' and unknown junk) resolves
        // to the control-plane local restic binary — unknown values fail toward
        // the documented default, mirroring the repo's env-key fall-through convention.
        $this->app->bind(SnapshotBrowser::class, function (): SnapshotBrowser {
            $runtime = (string) config('restore.browse_runtime', 'control_plane');

            return $runtime === 'target'
                ? new TargetHostResticBrowser(app(ServerExecutor::class))
                : new ControlPlaneResticBrowser(app(ResticProcessRunner::class));
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();

        $this->registerPolicies();

        $this->configureLivewireUpdateThrottle();

        $this->registerAuditListeners();

        $this->applyLockoutMiddleware();

        // Safety net: close any cached SSH connections when an HTTP request
        // (or console command) finishes. Queue workers don't fire `terminating`
        // between jobs, so long-running jobs must call disconnectAll() explicitly
        // — this listener never serves as their cleanup mechanism.
        app()->terminating(function (): void {
            app(SshServerExecutor::class)->disconnectAll();
        });
    }

    /**
     * Apply the lockout dispatch middleware to the login route.
     * This middleware must run BEFORE the throttle middleware so it can catch
     * the TooManyRequestsHttpException thrown by the throttle middleware.
     */
    private function applyLockoutMiddleware(): void
    {
        // Routes are registered by FortifyServiceProvider during boot.
        // Defer until all providers have booted.
        $this->app->booted(function (): void {
            $routes = app('router')->getRoutes()->getRoutes();
            foreach ($routes as $route) {
                if ($route->getName() === 'login.store' && $route->uri() === 'login' && in_array('POST', $route->methods())) {
                    // Prepend middleware so it runs before throttle:login
                    $action = $route->getAction();
                    $existing = $action['middleware'] ?? [];
                    // Remove if already present to avoid duplicates
                    $existing = array_filter($existing, fn ($m) => $m !== 'dispatch.lockout');
                    $action['middleware'] = array_merge(['dispatch.lockout'], $existing);

                    // Must use setAction to persist the change (getAction returns a copy)
                    $route->setAction($action);

                    // Clear the computed middleware cache so gatherMiddleware() picks up the change
                    $reflection = new \ReflectionClass($route);
                    $property = $reflection->getProperty('computedMiddleware');
                    $property->setAccessible(true);
                    $property->setValue($route, null);
                }
            }
        });
    }

    /**
     * Register Fortify session-event listeners that write audit logs.
     */
    private function registerAuditListeners(): void
    {
        Event::listen(Login::class, LoginListener::class);
        Event::listen(Logout::class, LogoutListener::class);
        Event::listen(Failed::class, FailedListener::class);
        Event::listen(Lockout::class, LockoutListener::class);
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
        Gate::policy(BackupRepository::class, BackupRepositoryPolicy::class);
        Gate::policy(Restore::class, RestorePolicy::class);
        Gate::policy(Alert::class, AlertPolicy::class);
        Gate::policy(VerificationRun::class, VerificationRunPolicy::class);
        Gate::policy(RecoveryScore::class, RecoveryScorePolicy::class);
        Gate::policy(Report::class, ReportPolicy::class);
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
