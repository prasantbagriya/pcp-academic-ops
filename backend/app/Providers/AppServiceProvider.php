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
            $this->auditProductionSecurityConfig();
        }

        RateLimiter::for('login', function (Request $request): array {
            $identifier = strtolower(trim((string) $request->input('identifier')));
            $limits = [
                Limit::perMinute(10)->by($request->ip().'|'.$identifier),
                Limit::perMinute(30)->by('login-ip|'.$request->ip()),
            ];
            if ($identifier !== '') {
                $limits[] = Limit::perMinute(30)->by('login-id|'.hash('sha256', $identifier));
            }

            return $limits;
        });

        RateLimiter::for('passkey-login', function (Request $request): array {
            $challengeId = trim((string) $request->input('challenge_id', ''));
            $limits = [
                Limit::perMinute(60)->by('pk-login-ip|'.$request->ip()),
            ];
            if ($challengeId !== '') {
                $limits[] = Limit::perMinute(5)->by('pk-login-ch|'.hash('sha256', $challengeId));
            }

            return $limits;
        });

        RateLimiter::for('otp', function (Request $request): array {
            $rawId = trim((string) ($request->input('identifier') ?? $request->input('phone') ?? ''));
            $challengeToken = trim((string) $request->input('challenge_token', ''));
            $key = $rawId !== ''
                ? strtolower($rawId)
                : ($challengeToken !== '' ? '2fa|'.hash('sha256', $challengeToken) : 'anon');

            $limits = [
                Limit::perMinute(8)->by($request->ip().'|'.$key),
                Limit::perMinute(20)->by('otp-ip|'.$request->ip()),
            ];

            if ($rawId !== '') {
                $acctHash = hash('sha256', strtolower($rawId));
                $limits[] = Limit::perMinute(15)->by('otp-acct|'.$acctHash);
                $limits[] = Limit::perHour(60)->by('otp-acct-hr|'.$acctHash);
            }

            return $limits;
        });

        RateLimiter::for('phone-lookup', function (Request $request): array {
            $normalized = app(\App\Services\FirebasePhoneAuthService::class)
                ->normalizePhone((string) $request->input('phone', ''));
            $phoneKey = hash('sha256', $normalized !== '' ? $normalized : 'anon');
            $globalHourly = max(1, (int) config('services.firebase.phone_lookup_global_hourly_limit', 60));
            $globalDaily = max(1, (int) config('services.firebase.phone_lookup_global_daily_limit', 250));
            $limitResponse = static function (string $bucket): \Closure {
                return static function (Request $req, array $headers) use ($bucket) {
                    if (\Illuminate\Support\Facades\Cache::add("phone_lookup_alert_{$bucket}", 1, now()->addHour())) {
                        \Illuminate\Support\Facades\Log::warning('phone_lookup_global_limit_hit', [
                            'bucket' => $bucket,
                            'ip_hash' => hash('sha256', (string) ($req->ip() ?? 'unknown')),
                        ]);
                    }

                    return response()->json([
                        'success' => false,
                        'message' => 'Mobile verification is temporarily busy. Please try again later or use email OTP.',
                    ], 429, $headers);
                };
            };

            return [
                Limit::perMinute(2)->by('phone-lookup-min|'.$phoneKey),
                Limit::perHour(5)->by('phone-lookup-hr|'.$phoneKey),
                Limit::perHour(10)->by('phone-lookup-ip|'.$request->ip()),
                Limit::perHour($globalHourly)->by('phone-lookup-global-hr')->response($limitResponse('hourly')),
                Limit::perDay($globalDaily)->by('phone-lookup-global-day')->response($limitResponse('daily')),
            ];
        });

        RateLimiter::for('public-tickets', function (Request $request): array {
            $ipHash = hash('sha256', (string) ($request->ip() ?? 'unknown'));

            return [
                Limit::perMinute(3)->by('public-tickets-min|'.$ipHash),
                Limit::perHour(10)->by('public-tickets-hr|'.$ipHash),
                Limit::perHour(50)->by('public-tickets-global-hr'),
            ];
        });

        RateLimiter::for('support-tickets', function (Request $request): array {
            $user = $request->user();
            $actorKey = $user?->id ? 'user|'.$user->id : 'ip|'.hash('sha256', (string) ($request->ip() ?? 'unknown'));

            if ($user && (bool) ($user->must_change_password ?? false)) {
                return [
                    Limit::perMinute(3)->by('support-tickets-mcp-min|'.$actorKey),
                    Limit::perHour(10)->by('support-tickets-mcp-hr|'.$actorKey),
                ];
            }

            return [
                Limit::perMinute(10)->by('support-tickets-min|'.$actorKey),
                Limit::perHour(40)->by('support-tickets-hr|'.$actorKey),
            ];
        });

        RateLimiter::for('password-verify', function (Request $request): array {
            $user = $request->user();
            $actorKey = $user?->id ? 'user|'.$user->id : 'ip|'.hash('sha256', (string) ($request->ip() ?? 'unknown'));
            $ipHash = hash('sha256', (string) ($request->ip() ?? 'unknown'));

            return [
                Limit::perMinute(10)->by('pw-verify-user|'.$actorKey),
                Limit::perMinute(20)->by('pw-verify-ip|'.$ipHash),
            ];
        });

        RateLimiter::for('api', function (Request $request): Limit {
            $actorKey = $request->user()?->id ? 'user|'.$request->user()->id : 'ip|'.$request->ip();

            return Limit::perMinute(180)->by($actorKey);
        });
    }

    /**
     * Log structured critical alerts (rate-limited to once/hour via cache) if production
     * runs with unsafe security configuration defaults. Never throws so CLI/recovery stays operable.
     */
    private function auditProductionSecurityConfig(): void
    {
        $issues = [];
        if ((bool) config('app.debug', false)) {
            $issues[] = 'APP_DEBUG=true';
        }
        if (! (bool) config('session.encrypt', false)) {
            $issues[] = 'SESSION_ENCRYPT=false';
        }
        if (! (bool) config('auth.admin_require_mfa', false)) {
            $issues[] = 'ADMIN_REQUIRE_MFA=false';
        }
        $cacheDefault = strtolower((string) config('cache.default', 'file'));
        if (in_array($cacheDefault, ['file', 'array', 'null', ''], true)) {
            $issues[] = "CACHE_STORE={$cacheDefault}";
        }
        if (! (bool) config('services.malware_scan.enabled', false)) {
            $issues[] = 'MAIL_AV_ENABLED=false';
        }
        if ($issues === []) {
            return;
        }

        try {
            if (\Illuminate\Support\Facades\Cache::add('prod_sec_config_alert_v1', 1, now()->addHour())) {
                \Illuminate\Support\Facades\Log::critical('production_security_config_weak', [
                    'issues' => $issues,
                ]);
            }
        } catch (\Throwable) {
            \Illuminate\Support\Facades\Log::critical('production_security_config_weak', [
                'issues' => $issues,
            ]);
        }
    }
}
