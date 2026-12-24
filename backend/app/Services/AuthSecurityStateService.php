<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class AuthSecurityStateService
{
    public function __construct(
        private readonly DualNotificationService $notificationService,
    ) {}

    public function loginIpHash(Request $request): string
    {
        return hash('sha256', (string) ($request->ip() ?? 'unknown'));
    }

    public function loginIpAttemptsKey(int $userId, Request $request): string
    {
        return "auth_login_attempts_{$userId}_{$this->loginIpHash($request)}";
    }

    public function loginIpLockKey(int $userId, Request $request): string
    {
        return "auth_login_lock_{$userId}_{$this->loginIpHash($request)}";
    }

    public function distributedStepUpKey(int $userId): string
    {
        return "auth_login_stepup_{$userId}";
    }

    public function requiresDistributedStepUp(User $user): bool
    {
        return Cache::has($this->distributedStepUpKey($user->id));
    }

    public function activeLoginLockUntil(User $user, Request $request, bool $hasSecurityCols): ?Carbon
    {
        if ($hasSecurityCols && $user->locked_until !== null && $user->locked_until->isFuture()) {
            return $user->locked_until;
        }

        $lockTs = Cache::get($this->loginIpLockKey($user->id, $request));
        if (is_numeric($lockTs) && (int) $lockTs > now()->getTimestamp()) {
            return Carbon::createFromTimestamp((int) $lockTs);
        }

        return null;
    }

    public function recordFailedLoginAttempt(User $user, Request $request): ?Carbon
    {
        $attemptsKey = $this->loginIpAttemptsKey($user->id, $request);
        $lockKey = $this->loginIpLockKey($user->id, $request);

        $lockedUntil = Cache::lock("lock_{$attemptsKey}", 5)->block(3, function () use ($attemptsKey, $lockKey, $user, $request): ?Carbon {
            $nowTs = now()->getTimestamp();
            $state = Cache::get($attemptsKey);
            if (! is_array($state) || (int) ($state['expires_at'] ?? 0) <= $nowTs) {
                $attempts = 1;
                $expiresAtTs = $nowTs + 900;
            } else {
                $attempts = (int) ($state['count'] ?? 0) + 1;
                $expiresAtTs = (int) $state['expires_at'];
            }

            if ($attempts >= 5) {
                Cache::forget($attemptsKey);
                $lockedUntil = now()->addMinutes(15);
                Cache::put($lockKey, $lockedUntil->getTimestamp(), $lockedUntil);
                $alertKey = "auth_lockout_alert_{$user->id}_{$this->loginIpHash($request)}";
                if (Cache::add($alertKey, 1, now()->addMinutes(15))) {
                    $this->notifyOwnerOfLockout($user, $request);
                }

                return $lockedUntil;
            }

            Cache::put($attemptsKey, [
                'count' => $attempts,
                'expires_at' => $expiresAtTs,
            ], Carbon::createFromTimestamp($expiresAtTs));

            return null;
        });

        // Track high-volume distributed password-spraying across IPs without locking out legitimate networks.
        $globalKey = "auth_login_global_fail_{$user->id}";
        $shouldAlertDistributed = Cache::lock("lock_{$globalKey}", 5)->block(3, function () use ($globalKey, $user): bool {
            $nowTs = now()->getTimestamp();
            $state = Cache::get($globalKey);
            if (! is_array($state) || (int) ($state['expires_at'] ?? 0) <= $nowTs) {
                $count = 1;
                $expiresAtTs = $nowTs + 900;
            } else {
                $count = (int) ($state['count'] ?? 0) + 1;
                $expiresAtTs = (int) $state['expires_at'];
            }

            Cache::put($globalKey, [
                'count' => $count,
                'expires_at' => $expiresAtTs,
            ], Carbon::createFromTimestamp($expiresAtTs));

            if ($count >= 20) {
                // Activate 15-minute mandatory Email OTP step-up across all IPs without locking out legitimate users.
                Cache::put($this->distributedStepUpKey($user->id), 1, now()->addMinutes(15));
            }

            return $count >= 20 && Cache::add("auth_dist_alert_{$user->id}", 1, now()->addMinutes(15));
        });

        if ($shouldAlertDistributed) {
            $this->notifyOwnerOfLockout(
                $user,
                $request,
                eventType: 'SECURITY_DISTRIBUTED_LOGIN_ATTACK',
                eventLabel: 'Distributed Sign-In Alert',
                title: "Multiple Failed Logins: {$user->email}",
                reason: '20+ failed password attempts detected across networks in 15 minutes. Mandatory Email OTP step-up activated for 15 minutes while keeping legitimate sign-in available.',
            );
        }

        return $lockedUntil;
    }

    public function clearLoginLockoutState(User $user, Request $request, bool $hasSecurityCols): void
    {
        Cache::forget($this->loginIpAttemptsKey($user->id, $request));
        Cache::forget($this->loginIpLockKey($user->id, $request));

        if ($hasSecurityCols && ((int) ($user->failed_login_attempts ?? 0) > 0 || $user->locked_until !== null)) {
            $user->forceFill([
                'failed_login_attempts' => 0,
                'locked_until' => null,
            ])->save();
        }
    }

    public function revokeDatabaseSessionsForUser(int $userId, ?string $exceptSessionId = null): void
    {
        if (config('session.driver') !== 'database' || ! Schema::hasTable('sessions')) {
            return;
        }

        DB::table('sessions')
            ->where('user_id', $userId)
            ->when($exceptSessionId !== null && $exceptSessionId !== '', fn ($q) => $q->where('id', '!=', $exceptSessionId))
            ->delete();
    }

    public function notifyOwnerOfLockout(
        User $lockedUser,
        Request $request,
        string $eventType = 'SECURITY_ACCOUNT_LOCKOUT',
        string $eventLabel = 'Security Lockout Alert',
        ?string $title = null,
        string $reason = '5 consecutive failed password attempts from this network triggered a 15-minute IP-scoped lockout.',
    ): void {
        $owners = User::query()
            ->where('is_active', true)
            ->where('id', '!=', $lockedUser->id)
            ->where(function ($q): void {
                $q->where('role', 'ADMIN_HEAD')
                    ->orWhere('is_super_admin', true)
                    ->orWhere('role', 'PLATFORM_OWNER');
            })
            ->limit(5)
            ->get();

        $today = now('Asia/Kolkata')->toDateString();
        $ip = (string) ($request->ip() ?? 'unknown');
        foreach ($owners as $owner) {
            $this->notificationService->notifyChange(
                faculty: null,
                targetUser: $owner,
                scheduleDate: $today,
                eventType: $eventType,
                eventLabel: $eventLabel,
                title: $title ?? "Account Locked (IP): {$lockedUser->email}",
                reason: $reason,
                changes: [
                    ['field' => 'Account', 'old' => 'Active', 'new' => $eventType === 'SECURITY_ACCOUNT_LOCKOUT' ? "IP Locked 15m ({$lockedUser->email})" : "OTP Step-Up 15m ({$lockedUser->email})"],
                    ['field' => 'Source IP', 'old' => '—', 'new' => $ip],
                ],
                actor: $lockedUser,
                targetUrl: '/setup',
            );
        }
    }
}
