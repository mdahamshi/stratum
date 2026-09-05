<?php

namespace App\Providers;

use App\Contracts\ServerExecutor;
use App\Services\Classification\CuratedRuleMatcher;
use App\Services\SshConnection;
use App\Services\SshServerExecutor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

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

        // Safety net: close any cached SSH connections when an HTTP request
        // (or console command) finishes. Queue workers don't fire `terminating`
        // between jobs, so long-running jobs must call disconnectAll() explicitly
        // — this listener never serves as their cleanup mechanism.
        app()->terminating(function (): void {
            app(SshServerExecutor::class)->disconnectAll();
        });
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
