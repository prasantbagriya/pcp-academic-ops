<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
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

        // Permanently block destructive Artisan database wipe/reset operations outside automated tests.
        DB::prohibitDestructiveCommands(! $this->app->environment('testing'));

        if ($this->app->environment('production')) {
            URL::forceScheme('https');
        }

        RateLimiter::for('login', function (Request $request): array {
            $identifier = strtolower((string) $request->input('identifier'));

            return [
                Limit::perMinute(10)->by($request->ip().'|'.$identifier),
                Limit::perMinute(30)->by('login-ip|'.$request->ip()),
            ];
        });

        RateLimiter::for('otp', function (Request $request): array {
            $key = strtolower((string) ($request->input('identifier') ?? $request->input('phone') ?? 'anon'));

            return [
                Limit::perMinute(8)->by($request->ip().'|'.$key),
                Limit::perMinute(20)->by('otp-ip|'.$request->ip()),
            ];
        });

        RateLimiter::for('phone-lookup', function (Request $request): array {
            $normalized = app(\App\Services\FirebasePhoneAuthService::class)
                ->normalizePhone((string) $request->input('phone', ''));
            $phoneKey = hash('sha256', $normalized !== '' ? $normalized : 'anon');

            return [
                Limit::perMinute(2)->by('phone-lookup-min|'.$phoneKey),
                Limit::perHour(5)->by('phone-lookup-hr|'.$phoneKey),
                Limit::perHour(10)->by('phone-lookup-ip|'.$request->ip()),
            ];
        });

        RateLimiter::for('api', function (Request $request): Limit {
            $actorKey = $request->user()?->id ? 'user|'.$request->user()->id : 'ip|'.$request->ip();

            return Limit::perMinute(180)->by($actorKey);
        });
    }
}
