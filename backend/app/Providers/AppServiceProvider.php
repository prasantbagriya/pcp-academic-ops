<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        Model::preventLazyLoading(! $this->app->isProduction());

        RateLimiter::for('login', function (Request $request): Limit {
            return Limit::perMinute(10)->by($request->ip().'|'.strtolower((string) $request->input('identifier')));
        });

        RateLimiter::for('otp', function (Request $request): Limit {
            $key = $request->input('identifier') ?? $request->input('phone') ?? 'anon';

            return Limit::perMinute(8)->by($request->ip().'|'.strtolower((string) $key));
        });
    }
}
