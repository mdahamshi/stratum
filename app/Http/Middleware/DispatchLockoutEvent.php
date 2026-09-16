<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpFoundation\Response;

class DispatchLockoutEvent
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Only act on the login route
        $route = Route::current();
        $isLoginRoute = $route && $route->getName() === 'login.store' && $request->isMethod('POST');

        if ($isLoginRoute) {
            $key = $this->resolveThrottleKey($request);
            $maxAttempts = $this->resolveMaxAttempts($request);

            // Pre-check: if already rate-limited, dispatch Lockout event before throttle throws
            if (RateLimiter::attempts($key) >= $maxAttempts) {
                Event::dispatch(new Lockout($request));
            }
        }

        // Let the request continue - throttle middleware will throw TooManyRequestsHttpException as normal
        return $next($request);
    }

    private function resolveThrottleKey(Request $request): string
    {
        // Match FortifyServiceProvider::configureRateLimiting() exactly:
        // Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip())
        $username = $request->input(Fortify::username()) ?? '';
        $ip = $request->ip();

        return Str::transliterate(Str::lower($username.'|'.$ip));
    }

    private function resolveMaxAttempts(Request $request): int
    {
        $limiter = RateLimiter::limiter('login');

        if ($limiter instanceof Closure) {
            $limit = $limiter($request);
            if ($limit instanceof Limit) {
                return $limit->maxAttempts;
            }
        }

        return 5;
    }
}
