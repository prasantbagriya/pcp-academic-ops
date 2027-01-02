<?php

declare(strict_types=1);

namespace App\SupportDesk\Services;

use App\Enums\UserRole;
use App\Models\Campus;
use App\Models\User;
use App\SupportDesk\Models\SupportTicket;
use App\SupportDesk\Models\UserLoginEvent;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class SupportAnalyticsService
{
    public const TZ = 'Asia/Kolkata';

    public const LIVE_WINDOW_MINUTES = 15;

    public const MAX_RANGE_DAYS = 90;

    /**
     * Non-blocking login event recorder called on successful cookie or token login.
     */
    public static function recordLoginEvent(Request $request, User $user, string $authMode): void
    {
        try {
            if (! Schema::hasTable('user_login_events')) {
                return;
            }

            $nowIst = Carbon::now(self::TZ);
            $ua = substr((string) $request->userAgent(), 0, 255);
            $device = self::classifyUserAgent($ua);

            UserLoginEvent::query()->create([
                'user_id' => $user->id,
                'campus_id' => $user->campus_id,
                'user_role' => $user->role?->value ?? 'TEACHER',
                'auth_mode' => $authMode === 'bearer' ? 'bearer' : 'cookie',
                'device_type' => $device['type'],
                'device_label' => $device['label'],
                'ip_address' => substr((string) ($request->ip() ?? ''), 0, 45) ?: null,
                'user_agent' => $ua !== '' ? $ua : null,
                'login_date_ist' => $nowIst->toDateString(),
                'logged_in_at' => now(),
            ]);
        } catch (\Throwable) {
            // Telemetry must never block user authentication.
        }
    }

    /**
     * @return array{type: string, label: string}
     */
    public static function classifyUserAgent(?string $userAgent): array
    {
        $ua = trim((string) $userAgent);
        if ($ua === '') {
            return ['type' => 'API', 'label' => 'Unknown / API'];
        }
        $lower = strtolower($ua);

        $browser = match (true) {
            str_contains($lower, 'edg/') || str_contains($lower, 'edga') => 'Edge',
            str_contains($lower, 'opr/') || str_contains($lower, 'opera') => 'Opera',
            str_contains($lower, 'firefox/') => 'Firefox',
            str_contains($lower, 'chrome/') || str_contains($lower, 'crios/') => 'Chrome',
            str_contains($lower, 'safari/') => 'Safari',
            default => 'Browser',
        };

        $isAndroid = str_contains($lower, 'android');
        $isIos = str_contains($lower, 'iphone') || str_contains($lower, 'ipad') || str_contains($lower, 'ipod');
        $isWebView = str_contains($lower, '; wv')
            || str_contains($lower, 'capacitor')
            || str_contains($lower, 'scheduler.app');

        if ($isAndroid && $isWebView) {
            return ['type' => 'ANDROID_APP', 'label' => 'Android App'];
        }
        if ($isIos && $isWebView) {
            return ['type' => 'IOS_APP', 'label' => 'iOS App'];
        }
        if ($isAndroid) {
            return ['type' => 'MOBILE_WEB', 'label' => "Android · {$browser}"];
        }
        if ($isIos) {
            $dev = str_contains($lower, 'ipad') ? 'iPad' : 'iPhone';

            return ['type' => 'MOBILE_WEB', 'label' => "{$dev} · {$browser}"];
        }
        if (str_contains($lower, 'mobile')) {
            return ['type' => 'MOBILE_WEB', 'label' => "Mobile · {$browser}"];
        }
        if (str_contains($lower, 'windows')) {
            return ['type' => 'DESKTOP_WEB', 'label' => "Windows · {$browser}"];
        }
        if (str_contains($lower, 'macintosh') || str_contains($lower, 'mac os x')) {
            return ['type' => 'DESKTOP_WEB', 'label' => "macOS · {$browser}"];
        }
        if (str_contains($lower, 'cros')) {
            return ['type' => 'DESKTOP_WEB', 'label' => "ChromeOS · {$browser}"];
        }
        if (str_contains($lower, 'linux')) {
            return ['type' => 'DESKTOP_WEB', 'label' => "Linux · {$browser}"];
        }

        return ['type' => 'API', 'label' => 'API / Client'];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{date_from: string, date_to: string, campus_id: int|null, role: string|null, days: list<string>}
     */
    private function normalizeFilters(array $params): array
    {
        $nowIst = Carbon::now(self::TZ);
        $today = $nowIst->toDateString();

        $rawTo = trim((string) ($params['date_to'] ?? $today));
        $rawFrom = trim((string) ($params['date_from'] ?? $nowIst->copy()->subDays(13)->toDateString()));
        $dateTo = Carbon::canBeCreatedFromFormat($rawTo, 'Y-m-d') ? $rawTo : $today;
        $dateFrom = Carbon::canBeCreatedFromFormat($rawFrom, 'Y-m-d') ? $rawFrom : $nowIst->copy()->subDays(13)->toDateString();
        if ($dateFrom > $dateTo) {
            [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
        }
        $fromC = Carbon::createFromFormat('Y-m-d', $dateFrom, self::TZ);
        $toC = Carbon::createFromFormat('Y-m-d', $dateTo, self::TZ);
        if ($fromC && $toC && $fromC->diffInDays($toC) >= self::MAX_RANGE_DAYS) {
            $dateFrom = $toC->copy()->subDays(self::MAX_RANGE_DAYS - 1)->toDateString();
            $fromC = Carbon::createFromFormat('Y-m-d', $dateFrom, self::TZ);
        }

        $days = [];
        if ($fromC && $toC) {
            foreach (CarbonPeriod::create($fromC, $toC) as $day) {
                $days[] = $day->toDateString();
            }
        }

        $campusRaw = $params['campus_id'] ?? null;
        $campusId = ($campusRaw !== null && $campusRaw !== '' && is_numeric($campusRaw) && (int) $campusRaw > 0)
            ? (int) $campusRaw
            : null;
        $roleRaw = strtoupper(trim((string) ($params['role'] ?? '')));
        $validRoles = array_map(static fn (UserRole $r): string => $r->value, UserRole::cases());
        $role = ($roleRaw !== '' && $roleRaw !== 'ALL' && in_array($roleRaw, $validRoles, true) && $roleRaw !== UserRole::PLATFORM_OWNER->value)
            ? $roleRaw
            : null;

        return [
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'campus_id' => $campusId,
            'role' => $role,
            'days' => $days,
        ];
    }

    /**
     * Gather aggregated per-user snapshots safely without exposing secrets, passwords, or push keys.
     *
     * @param  array{date_from: string, date_to: string, campus_id: int|null, role: string|null, days: list<string>}  $f
     * @return array<string, mixed>
     */
    private function buildSnapshot(array $f): array
    {
        $now = now();
        $nowIst = Carbon::now(self::TZ);
        $todayIst = $nowIst->toDateString();
        $liveCutoffEpoch = $now->copy()->subMinutes(self::LIVE_WINDOW_MINUTES)->getTimestamp();
        $liveCutoffDt = $now->copy()->subMinutes(self::LIVE_WINDOW_MINUTES);
        $sevenDaysAgoDt = $nowIst->copy()->subDays(6)->startOfDay()->setTimezone((string) config('app.timezone', self::TZ));
        $rangeStartStorage = Carbon::createFromFormat('Y-m-d H:i:s', "{$f['date_from']} 00:00:00", self::TZ)
            ->setTimezone((string) config('app.timezone', self::TZ));
        $rangeEndStorage = Carbon::createFromFormat('Y-m-d H:i:s', "{$f['date_to']} 23:59:59", self::TZ)
            ->setTimezone((string) config('app.timezone', self::TZ));

        $campuses = Campus::query()->orderBy('sort_order')->orderBy('name')->get(['id', 'code', 'name', 'short_name']);
        $campusById = $campuses->keyBy('id');

        $hasFacultyTable = Schema::hasTable('faculty');
        $userQuery = User::query()
            ->select([
                'id',
                'name',
                'email',
                'phone',
                'role',
                'campus_id',
                'is_active',
                'is_super_admin',
                'must_change_password',
                'two_factor_otp_enabled',
                'created_at',
            ])
            ->where('role', '!=', UserRole::PLATFORM_OWNER->value);
        if ($hasFacultyTable) {
            $userQuery->with(['faculty:id,user_id,faculty_code,home_campus_id']);
        }
        if ($f['campus_id'] !== null) {
            $userQuery->where('campus_id', $f['campus_id']);
        }
        if ($f['role'] !== null) {
            $userQuery->where('role', $f['role']);
        }
        $users = $userQuery->orderBy('name')->get();
        $userIds = $users->pluck('id')->all();

        $ownerCount = User::query()->where('role', UserRole::PLATFORM_OWNER->value)->count();

        // 1. Live cookie sessions
        $sessionsByUser = [];
        $sessionUaByUser = [];
        if ($userIds !== [] && Schema::hasTable('sessions')) {
            $sessRows = DB::table('sessions')
                ->whereIn('user_id', $userIds)
                ->select(['user_id', 'last_activity', 'user_agent'])
                ->get();
            foreach ($sessRows as $sr) {
                $uid = (int) $sr->user_id;
                $ts = (int) $sr->last_activity;
                if (! isset($sessionsByUser[$uid])) {
                    $sessionsByUser[$uid] = ['count' => 0, 'live' => false, 'last_ts' => 0];
                }
                $sessionsByUser[$uid]['count']++;
                if ($ts >= $liveCutoffEpoch) {
                    $sessionsByUser[$uid]['live'] = true;
                }
                if ($ts >= $sessionsByUser[$uid]['last_ts']) {
                    $sessionsByUser[$uid]['last_ts'] = $ts;
                    if (! empty($sr->user_agent)) {
                        $sessionUaByUser[$uid] = (string) $sr->user_agent;
                    }
                }
            }
        }

        // 2. Sanctum bearer tokens
        $tokensByUser = [];
        if ($userIds !== [] && Schema::hasTable('personal_access_tokens')) {
            $tokRows = DB::table('personal_access_tokens')
                ->where('tokenable_type', User::class)
                ->whereIn('tokenable_id', $userIds)
                ->select(['tokenable_id', 'name', 'last_used_at', 'created_at'])
                ->get();
            foreach ($tokRows as $tr) {
                $uid = (int) $tr->tokenable_id;
                if (! isset($tokensByUser[$uid])) {
                    $tokensByUser[$uid] = ['count' => 0, 'live' => false, 'last_at' => null, 'device_name' => null];
                }
                $tokensByUser[$uid]['count']++;
                $lastRaw = $tr->last_used_at ?: $tr->created_at;
                if ($lastRaw !== null) {
                    $lastC = Carbon::parse($lastRaw);
                    if ($lastC->greaterThanOrEqualTo($liveCutoffDt)) {
                        $tokensByUser[$uid]['live'] = true;
                    }
                    if ($tokensByUser[$uid]['last_at'] === null || $lastC->greaterThan($tokensByUser[$uid]['last_at'])) {
                        $tokensByUser[$uid]['last_at'] = $lastC;
                        $tokensByUser[$uid]['device_name'] = (string) ($tr->name ?? '');
                    }
                }
            }
        }

        // 3. Push subscriptions (App Installs / Push ON vs OFF — NEVER select endpoint, public_key, or auth_token!)
        $pushByUser = [];
        if ($userIds !== [] && Schema::hasTable('push_subscriptions')) {
            $pushRows = DB::table('push_subscriptions')
                ->whereIn('user_id', $userIds)
                ->select(['user_id', 'content_encoding', 'user_agent', 'last_used_at', 'updated_at'])
                ->get();
            foreach ($pushRows as $pr) {
                $uid = (int) $pr->user_id;
                if (! isset($pushByUser[$uid])) {
                    $pushByUser[$uid] = ['fcm' => 0, 'web' => 0, 'last_at' => null, 'ua' => null];
                }
                $enc = strtolower(trim((string) ($pr->content_encoding ?? '')));
                if ($enc === 'fcm') {
                    $pushByUser[$uid]['fcm']++;
                } else {
                    $pushByUser[$uid]['web']++;
                }
                $rawAt = $pr->last_used_at ?: $pr->updated_at;
                if ($rawAt !== null) {
                    $atC = Carbon::parse($rawAt);
                    if ($pushByUser[$uid]['last_at'] === null || $atC->greaterThan($pushByUser[$uid]['last_at'])) {
                        $pushByUser[$uid]['last_at'] = $atC;
                        if (! empty($pr->user_agent)) {
                            $pushByUser[$uid]['ua'] = (string) $pr->user_agent;
                        }
                    }
                }
            }
        }

        // 4. Passkeys
        $passkeysByUser = [];
        if ($userIds !== [] && Schema::hasTable('user_passkeys')) {
            $pkRows = DB::table('user_passkeys')
                ->whereIn('user_id', $userIds)
                ->where('is_active', true)
                ->selectRaw('user_id, COUNT(*) as cnt')
                ->groupBy('user_id')
                ->pluck('cnt', 'user_id');
            foreach ($pkRows as $uid => $cnt) {
                $passkeysByUser[(int) $uid] = (int) $cnt;
            }
        }

        // 5. Login Events history (permanent tracking going forward)
        $loginStatsByUser = [];
        $dailyLoginUsers = [];
        $dailyLoginCounts = [];
        $dailyAppLogins = [];
        $dailyWebLogins = [];
        $hasLoginEventsTable = Schema::hasTable('user_login_events');
        $loginEventsTotalInRange = 0;

        if ($userIds !== [] && $hasLoginEventsTable) {
            // SQL aggregate for range metrics (avoids 15k row cap & silent truncation; DateFilter handles SQLite date format)
            $rangeAggsQuery = UserLoginEvent::query()
                ->whereIn('user_id', $userIds)
                ->selectRaw('user_id, login_date_ist, device_type, COUNT(*) as cnt')
                ->groupBy('user_id', 'login_date_ist', 'device_type');
            \App\Support\DateFilter::range($rangeAggsQuery, 'login_date_ist', $f['date_from'], $f['date_to']);
            $rangeAggs = $rangeAggsQuery->toBase()->get();

            foreach ($rangeAggs as $ra) {
                $uid = (int) $ra->user_id;
                $loginDate = substr((string) $ra->login_date_ist, 0, 10);
                $devType = (string) ($ra->device_type ?? 'DESKTOP_WEB');
                $cnt = (int) ($ra->cnt ?? 0);

                if (! isset($loginStatsByUser[$uid])) {
                    $loginStatsByUser[$uid] = [
                        'last_login_at' => null,
                        'last_login_date' => '',
                        'device_type' => $devType,
                        'device_label' => '',
                        'logins_in_range' => 0,
                        'days_in_range' => [],
                        'has_app_login' => false,
                    ];
                }
                if (in_array($devType, ['ANDROID_APP', 'IOS_APP'], true)) {
                    $loginStatsByUser[$uid]['has_app_login'] = true;
                }
                $loginStatsByUser[$uid]['logins_in_range'] += $cnt;
                $loginStatsByUser[$uid]['days_in_range'][$loginDate] = true;
                $loginEventsTotalInRange += $cnt;
                $dailyLoginCounts[$loginDate] = ($dailyLoginCounts[$loginDate] ?? 0) + $cnt;
                $dailyLoginUsers[$loginDate][$uid] = true;
                if (in_array($devType, ['ANDROID_APP', 'IOS_APP'], true)) {
                    $dailyAppLogins[$loginDate] = ($dailyAppLogins[$loginDate] ?? 0) + $cnt;
                } else {
                    $dailyWebLogins[$loginDate] = ($dailyWebLogins[$loginDate] ?? 0) + $cnt;
                }
            }

            // Latest login timestamp + device per user via grouped MAX(id) join
            $latestLoginIds = DB::table('user_login_events')
                ->whereIn('user_id', $userIds)
                ->selectRaw('MAX(id) as max_id')
                ->groupBy('user_id')
                ->pluck('max_id')
                ->all();
            if ($latestLoginIds !== []) {
                $latestRows = DB::table('user_login_events')
                    ->whereIn('id', $latestLoginIds)
                    ->select(['user_id', 'login_date_ist', 'logged_in_at', 'device_type', 'device_label'])
                    ->get();
                foreach ($latestRows as $er) {
                    $uid = (int) $er->user_id;
                    $loggedAt = $er->logged_in_at ? Carbon::parse($er->logged_in_at) : null;
                    $devType = (string) ($er->device_type ?? 'DESKTOP_WEB');
                    if (! isset($loginStatsByUser[$uid])) {
                        $loginStatsByUser[$uid] = [
                            'last_login_at' => $loggedAt,
                            'last_login_date' => substr((string) $er->login_date_ist, 0, 10),
                            'device_type' => $devType,
                            'device_label' => (string) ($er->device_label ?? ''),
                            'logins_in_range' => 0,
                            'days_in_range' => [],
                            'has_app_login' => in_array($devType, ['ANDROID_APP', 'IOS_APP'], true),
                        ];
                    } else {
                        $loginStatsByUser[$uid]['last_login_at'] = $loggedAt;
                        $loginStatsByUser[$uid]['last_login_date'] = substr((string) $er->login_date_ist, 0, 10);
                        $loginStatsByUser[$uid]['device_type'] = $devType;
                        $loginStatsByUser[$uid]['device_label'] = (string) ($er->device_label ?? '');
                        if (in_array($devType, ['ANDROID_APP', 'IOS_APP'], true)) {
                            $loginStatsByUser[$uid]['has_app_login'] = true;
                        }
                    }
                }
            }

            // Capture app-login presence across full history via distinct SQL query
            $appLoginUserIds = DB::table('user_login_events')
                ->whereIn('user_id', $userIds)
                ->whereIn('device_type', ['ANDROID_APP', 'IOS_APP'])
                ->distinct()
                ->pluck('user_id')
                ->all();
            foreach ($appLoginUserIds as $auid) {
                $uid = (int) $auid;
                if (isset($loginStatsByUser[$uid])) {
                    $loginStatsByUser[$uid]['has_app_login'] = true;
                }
            }
        }

        // 6. Audit trails fallback for historical last_seen_at (when user_login_events is freshly added)
        $auditLastByUser = [];
        if ($userIds !== [] && Schema::hasTable('audit_trails')) {
            $auditRows = DB::table('audit_trails')
                ->whereIn('actor_user_id', $userIds)
                ->selectRaw('actor_user_id, MAX(created_at) as last_at')
                ->groupBy('actor_user_id')
                ->get();
            foreach ($auditRows as $ar) {
                if ($ar->last_at !== null) {
                    $auditLastByUser[(int) $ar->actor_user_id] = Carbon::parse($ar->last_at);
                }
            }
        }

        // 7. Notification Logs in range (and counts per user, event type, channel, status, daily trend)
        $notifByUser = [];
        $notifByChannel = [];
        $notifByStatus = [];
        $notifByEvent = [];
        $dailyNotifs = [];
        $totalNotifications = 0;
        $deliveredCount = 0;
        $failedCount = 0;
        $queuedOrSkippedCount = 0;
        $uniqueNotifRecipients = [];
        $hasNotifTable = Schema::hasTable('notification_logs');

        if ($userIds !== [] && $hasNotifTable) {
            // Stream notification logs via cursor to keep memory O(1) while preserving exact IST day bucketing.
            $notifCursor = DB::table('notification_logs')
                ->whereIn('user_id', $userIds)
                ->whereBetween('created_at', [$rangeStartStorage, $rangeEndStorage])
                ->select(['user_id', 'channel', 'event_type', 'status', 'sent_at', 'created_at'])
                ->cursor();

            foreach ($notifCursor as $nr) {
                $uid = (int) $nr->user_id;
                $chan = strtoupper(trim((string) ($nr->channel ?? 'UNKNOWN')));
                $stat = strtoupper(trim((string) ($nr->status ?? 'QUEUED')));
                $evt = strtoupper(trim((string) ($nr->event_type ?? 'GENERAL')));
                $ts = $nr->sent_at ?: $nr->created_at;
                $tsC = $ts !== null ? Carbon::parse($ts) : null;
                $dayIst = $tsC ? $tsC->copy()->setTimezone(self::TZ)->toDateString() : $todayIst;

                $totalNotifications++;
                $uniqueNotifRecipients[$uid] = true;

                $isFailed = in_array($stat, ['FAILED', 'ERROR', 'BOUNCED'], true);
                $isDelivered = in_array($stat, ['SENT', 'DELIVERED', 'LOGGED', 'SUCCESS'], true);

                if ($isFailed) {
                    $failedCount++;
                } elseif ($isDelivered) {
                    $deliveredCount++;
                } else {
                    $queuedOrSkippedCount++;
                }

                $notifByChannel[$chan] = ($notifByChannel[$chan] ?? 0) + 1;
                $notifByStatus[$stat] = ($notifByStatus[$stat] ?? 0) + 1;

                if (! isset($notifByEvent[$evt])) {
                    $notifByEvent[$evt] = ['event_type' => $evt, 'total' => 0, 'delivered' => 0, 'failed' => 0, 'users' => []];
                }
                $notifByEvent[$evt]['total']++;
                if ($isDelivered) {
                    $notifByEvent[$evt]['delivered']++;
                }
                if ($isFailed) {
                    $notifByEvent[$evt]['failed']++;
                }
                $notifByEvent[$evt]['users'][$uid] = true;

                if (! isset($dailyNotifs[$dayIst])) {
                    $dailyNotifs[$dayIst] = ['total' => 0, 'delivered' => 0, 'failed' => 0];
                }
                $dailyNotifs[$dayIst]['total']++;
                if ($isDelivered) {
                    $dailyNotifs[$dayIst]['delivered']++;
                }
                if ($isFailed) {
                    $dailyNotifs[$dayIst]['failed']++;
                }

                if (! isset($notifByUser[$uid])) {
                    $notifByUser[$uid] = ['total' => 0, 'delivered' => 0, 'failed' => 0, 'last_at' => null];
                }
                $notifByUser[$uid]['total']++;
                if ($isDelivered) {
                    $notifByUser[$uid]['delivered']++;
                }
                if ($isFailed) {
                    $notifByUser[$uid]['failed']++;
                }
                if ($tsC !== null && ($notifByUser[$uid]['last_at'] === null || $tsC->greaterThan($notifByUser[$uid]['last_at']))) {
                    $notifByUser[$uid]['last_at'] = $tsC;
                }
            }
        }

        // 8. Build rich per-user rows
        $userRows = [];
        $wingBuckets = [];
        $roleBuckets = [];
        $deviceBuckets = [
            'ANDROID_APP' => 0,
            'IOS_APP' => 0,
            'MOBILE_WEB' => 0,
            'DESKTOP_WEB' => 0,
            'NO_DEVICE' => 0,
        ];

        $totalActiveUsers = 0;
        $totalInactiveUsers = 0;
        $liveNowCount = 0;
        $loggedInTodayCount = 0;
        $notLoggedInTodayCount = 0;
        $active7dCount = 0;
        $dormant7dCount = 0;
        $neverSeenCount = 0;
        $appInstalledCount = 0;
        $pushOnCount = 0;
        $pushOffCount = 0;
        $fcmUsersCount = 0;
        $webPushOnlyCount = 0;
        $bothPushCount = 0;
        $passkeyUsersCount = 0;
        $activeSessionsTotal = 0;
        $activeTokensTotal = 0;

        foreach ($users as $u) {
            $uid = (int) $u->id;
            $isActive = (bool) $u->is_active;
            $roleVal = $u->role?->value ?? 'TEACHER';
            $roleLabel = $u->role?->label() ?? $roleVal;
            $campusId = $u->campus_id !== null ? (int) $u->campus_id : null;
            $campus = $campusId !== null ? $campusById->get($campusId) : null;
            $wingKey = $campus !== null ? (string) $campus->id : 'GLOBAL';
            $wingCode = $campus !== null ? (string) $campus->code : 'GLOBAL';
            $wingName = $campus !== null ? (string) ($campus->short_name ?: $campus->name) : 'Global / Unassigned';

            $sess = $sessionsByUser[$uid] ?? ['count' => 0, 'live' => false, 'last_ts' => 0];
            $tok = $tokensByUser[$uid] ?? ['count' => 0, 'live' => false, 'last_at' => null, 'device_name' => null];
            $push = $pushByUser[$uid] ?? ['fcm' => 0, 'web' => 0, 'last_at' => null, 'ua' => null];
            $passkeys = $passkeysByUser[$uid] ?? 0;
            $lStat = $loginStatsByUser[$uid] ?? null;
            $nStat = $notifByUser[$uid] ?? ['total' => 0, 'delivered' => 0, 'failed' => 0, 'last_at' => null];

            $activeSessionsTotal += $sess['count'];
            $activeTokensTotal += $tok['count'];

            $candidates = array_values(array_filter([
                $lStat['last_login_at'] ?? null,
                $sess['last_ts'] > 0 ? Carbon::createFromTimestamp($sess['last_ts']) : null,
                $tok['last_at'],
                $push['last_at'],
                $auditLastByUser[$uid] ?? null,
            ]));
            $lastSeenAt = null;
            foreach ($candidates as $cand) {
                if ($lastSeenAt === null || $cand->greaterThan($lastSeenAt)) {
                    $lastSeenAt = $cand;
                }
            }
            $lastSeenIst = $lastSeenAt?->copy()->setTimezone(self::TZ);
            $lastLoginIst = ($lStat['last_login_at'] ?? null)?->copy()->setTimezone(self::TZ);

            $liveNow = $isActive && ($sess['live'] || $tok['live']);
            $seenToday = $isActive && (
                ($lastSeenIst !== null && $lastSeenIst->toDateString() === $todayIst)
                || ($lStat !== null && ($lStat['days_in_range'][$todayIst] ?? false))
                || $liveNow
            );
            $seen7d = $isActive && $lastSeenAt !== null && $lastSeenAt->greaterThanOrEqualTo($sevenDaysAgoDt);

            $loginStatus = match (true) {
                ! $isActive => 'INACTIVE',
                $liveNow => 'LIVE_NOW',
                $seenToday => 'TODAY',
                $seen7d => 'RECENT_7D',
                $lastSeenAt !== null => 'DORMANT',
                default => 'NEVER',
            };

            $fcmCount = $push['fcm'];
            $webCount = $push['web'];
            $pushEnabled = $fcmCount > 0 || $webCount > 0;
            $appInstalled = $fcmCount > 0 || ($lStat['has_app_login'] ?? false);

            // Classify primary device
            $primaryUa = $sessionUaByUser[$uid] ?? $push['ua'] ?? null;
            if ($lStat !== null && $lStat['device_type'] !== '') {
                $primaryDeviceType = $lStat['device_type'];
                $primaryDeviceLabel = $lStat['device_label'] !== '' ? $lStat['device_label'] : $primaryDeviceType;
            } elseif ($fcmCount > 0) {
                $classified = self::classifyUserAgent($primaryUa);
                $primaryDeviceType = $classified['type'] === 'IOS_APP' ? 'IOS_APP' : 'ANDROID_APP';
                $primaryDeviceLabel = $primaryDeviceType === 'IOS_APP' ? 'iOS App (FCM)' : 'Android App (FCM)';
            } elseif ($primaryUa !== null) {
                $classified = self::classifyUserAgent($primaryUa);
                $primaryDeviceType = $classified['type'];
                $primaryDeviceLabel = $classified['label'];
            } else {
                $primaryDeviceType = 'NO_DEVICE';
                $primaryDeviceLabel = 'No Device';
            }

            if ($isActive) {
                $totalActiveUsers++;
                if ($liveNow) {
                    $liveNowCount++;
                }
                if ($seenToday) {
                    $loggedInTodayCount++;
                } else {
                    $notLoggedInTodayCount++;
                }
                if ($seen7d) {
                    $active7dCount++;
                } elseif ($lastSeenAt !== null) {
                    $dormant7dCount++;
                } else {
                    $neverSeenCount++;
                }
                if ($pushEnabled) {
                    $pushOnCount++;
                } else {
                    $pushOffCount++;
                }
                if ($appInstalled) {
                    $appInstalledCount++;
                }
                if ($fcmCount > 0 && $webCount > 0) {
                    $bothPushCount++;
                } elseif ($fcmCount > 0) {
                    $fcmUsersCount++;
                } elseif ($webCount > 0) {
                    $webPushOnlyCount++;
                }
                if ($passkeys > 0) {
                    $passkeyUsersCount++;
                }

                $bucketDev = isset($deviceBuckets[$primaryDeviceType]) ? $primaryDeviceType : 'NO_DEVICE';
                $deviceBuckets[$bucketDev]++;
            } else {
                $totalInactiveUsers++;
            }

            // Track Wing rollup
            if (! isset($wingBuckets[$wingKey])) {
                $wingBuckets[$wingKey] = [
                    'campus_id' => $campusId,
                    'campus_code' => $wingCode,
                    'campus_name' => $wingName,
                    'total_users' => 0,
                    'active_users' => 0,
                    'inactive_users' => 0,
                    'live_now' => 0,
                    'logged_in_today' => 0,
                    'not_logged_in_today' => 0,
                    'active_7d' => 0,
                    'dormant_or_never' => 0,
                    'app_installed' => 0,
                    'push_on' => 0,
                    'push_off' => 0,
                    'notifications_sent' => 0,
                    'notifications_failed' => 0,
                    'login_rate_pct' => 0.0,
                    'push_on_pct' => 0.0,
                ];
            }
            $wingBuckets[$wingKey]['total_users']++;
            $wingBuckets[$wingKey]['notifications_sent'] += $nStat['total'];
            $wingBuckets[$wingKey]['notifications_failed'] += $nStat['failed'];
            if ($isActive) {
                $wingBuckets[$wingKey]['active_users']++;
                if ($liveNow) {
                    $wingBuckets[$wingKey]['live_now']++;
                }
                if ($seenToday) {
                    $wingBuckets[$wingKey]['logged_in_today']++;
                } else {
                    $wingBuckets[$wingKey]['not_logged_in_today']++;
                }
                if ($seen7d) {
                    $wingBuckets[$wingKey]['active_7d']++;
                } else {
                    $wingBuckets[$wingKey]['dormant_or_never']++;
                }
                if ($appInstalled) {
                    $wingBuckets[$wingKey]['app_installed']++;
                }
                if ($pushEnabled) {
                    $wingBuckets[$wingKey]['push_on']++;
                } else {
                    $wingBuckets[$wingKey]['push_off']++;
                }
            } else {
                $wingBuckets[$wingKey]['inactive_users']++;
            }

            // Track Role rollup
            if (! isset($roleBuckets[$roleVal])) {
                $roleBuckets[$roleVal] = [
                    'role' => $roleVal,
                    'role_label' => $roleLabel,
                    'total_users' => 0,
                    'active_users' => 0,
                    'live_now' => 0,
                    'logged_in_today' => 0,
                    'not_logged_in_today' => 0,
                    'app_installed' => 0,
                    'push_on' => 0,
                    'push_off' => 0,
                    'notifications_sent' => 0,
                    'notifications_failed' => 0,
                    'login_rate_pct' => 0.0,
                    'push_on_pct' => 0.0,
                ];
            }
            $roleBuckets[$roleVal]['total_users']++;
            $roleBuckets[$roleVal]['notifications_sent'] += $nStat['total'];
            $roleBuckets[$roleVal]['notifications_failed'] += $nStat['failed'];
            if ($isActive) {
                $roleBuckets[$roleVal]['active_users']++;
                if ($liveNow) {
                    $roleBuckets[$roleVal]['live_now']++;
                }
                if ($seenToday) {
                    $roleBuckets[$roleVal]['logged_in_today']++;
                } else {
                    $roleBuckets[$roleVal]['not_logged_in_today']++;
                }
                if ($appInstalled) {
                    $roleBuckets[$roleVal]['app_installed']++;
                }
                if ($pushEnabled) {
                    $roleBuckets[$roleVal]['push_on']++;
                } else {
                    $roleBuckets[$roleVal]['push_off']++;
                }
            }

            $userRows[] = [
                'id' => $uid,
                'name' => (string) $u->name,
                'email' => (string) $u->email,
                'phone' => $u->phone ? (string) $u->phone : null,
                'role' => $roleVal,
                'role_label' => $roleLabel,
                'campus_id' => $campusId,
                'campus_code' => $wingCode,
                'campus_name' => $wingName,
                'faculty_code' => ($hasFacultyTable && $u->relationLoaded('faculty')) ? ($u->faculty?->faculty_code ?? null) : null,
                'has_faculty_profile' => $hasFacultyTable && $u->relationLoaded('faculty') && $u->faculty !== null,
                'is_active' => $isActive,
                'is_super_admin' => (bool) $u->is_super_admin,
                'must_change_password' => (bool) $u->must_change_password,
                'two_factor_otp_enabled' => (bool) $u->two_factor_otp_enabled,
                'live_now' => $liveNow,
                'logged_in_today' => $seenToday,
                'login_status' => $loginStatus,
                'active_sessions_count' => $sess['count'],
                'active_tokens_count' => $tok['count'],
                'last_seen_at_iso' => $lastSeenIst?->toIso8601String(),
                'last_seen_at_ist' => $lastSeenIst?->format('d M Y, h:i A'),
                'last_login_at_ist' => $lastLoginIst?->format('d M Y, h:i A'),
                'logins_in_range' => (int) ($lStat['logins_in_range'] ?? 0),
                'login_days_in_range' => isset($lStat['days_in_range']) ? count($lStat['days_in_range']) : 0,
                'primary_device_type' => $primaryDeviceType,
                'primary_device_label' => $primaryDeviceLabel,
                'app_installed' => $appInstalled,
                'push_enabled' => $pushEnabled,
                'fcm_devices_count' => $fcmCount,
                'web_push_devices_count' => $webCount,
                'passkeys_count' => $passkeys,
                'notifications_received_count' => $nStat['total'],
                'notifications_delivered_count' => $nStat['delivered'],
                'notifications_failed_count' => $nStat['failed'],
                'last_notification_at_ist' => $nStat['last_at']?->copy()->setTimezone(self::TZ)->format('d M Y, h:i A'),
            ];
        }

        foreach ($wingBuckets as &$wb) {
            $wb['login_rate_pct'] = $wb['active_users'] > 0 ? round(($wb['logged_in_today'] / $wb['active_users']) * 100, 1) : 0.0;
            $wb['push_on_pct'] = $wb['active_users'] > 0 ? round(($wb['push_on'] / $wb['active_users']) * 100, 1) : 0.0;
        }
        unset($wb);

        foreach ($roleBuckets as &$rb) {
            $rb['login_rate_pct'] = $rb['active_users'] > 0 ? round(($rb['logged_in_today'] / $rb['active_users']) * 100, 1) : 0.0;
            $rb['push_on_pct'] = $rb['active_users'] > 0 ? round(($rb['push_on'] / $rb['active_users']) * 100, 1) : 0.0;
        }
        unset($rb);

        // 9. Broadcasts & Notice totals in range
        $broadcastRows = [];
        $broadcastsTotal = 0;
        $broadcastsSent = 0;
        $broadcastRecipientsSum = 0;
        $broadcastPushAttempted = 0;
        $broadcastPushDelivered = 0;
        if (Schema::hasTable('custom_push_broadcasts')) {
            $bQuery = DB::table('custom_push_broadcasts')
                ->whereBetween('created_at', [$rangeStartStorage, $rangeEndStorage])
                ->when($f['campus_id'] !== null, fn ($q) => $q->where('campus_id', $f['campus_id']))
                ->orderByDesc('id');
            $bAll = $bQuery->limit(100)->get([
                'id',
                'campus_id',
                'title',
                'category',
                'target_mode',
                'dispatch_mode',
                'status',
                'sent_at',
                'recipients_count',
                'push_attempted_count',
                'push_delivered_count',
                'fcm_configured',
                'created_at',
            ]);
            foreach ($bAll as $br) {
                $broadcastsTotal++;
                $stat = strtoupper((string) ($br->status ?? ''));
                if ($stat === 'SENT') {
                    $broadcastsSent++;
                }
                $broadcastRecipientsSum += (int) ($br->recipients_count ?? 0);
                $broadcastPushAttempted += (int) ($br->push_attempted_count ?? 0);
                $broadcastPushDelivered += (int) ($br->push_delivered_count ?? 0);
                $bc = $br->campus_id !== null ? $campusById->get((int) $br->campus_id) : null;
                $broadcastRows[] = [
                    'id' => (int) $br->id,
                    'campus_code' => $bc ? (string) $bc->code : 'ALL',
                    'title' => (string) $br->title,
                    'category' => (string) ($br->category ?? 'GENERAL'),
                    'target_mode' => (string) ($br->target_mode ?? 'ALL'),
                    'dispatch_mode' => (string) ($br->dispatch_mode ?? 'NOW'),
                    'status' => $stat,
                    'recipients_count' => (int) ($br->recipients_count ?? 0),
                    'push_attempted_count' => (int) ($br->push_attempted_count ?? 0),
                    'push_delivered_count' => (int) ($br->push_delivered_count ?? 0),
                    'fcm_configured' => (bool) ($br->fcm_configured ?? false),
                    'sent_at_ist' => $br->sent_at
                        ? Carbon::parse($br->sent_at)->setTimezone(self::TZ)->format('d M Y, h:i A')
                        : Carbon::parse($br->created_at)->setTimezone(self::TZ)->format('d M Y, h:i A'),
                ];
            }
        }

        $teacherNoticesCount = Schema::hasTable('teacher_notices')
            ? DB::table('teacher_notices')
                ->whereBetween('created_at', [$rangeStartStorage, $rangeEndStorage])
                ->when($f['campus_id'] !== null, fn ($q) => $q->where('campus_id', $f['campus_id']))
                ->count()
            : 0;
        $staffNoticesCount = Schema::hasTable('staff_notices')
            ? DB::table('staff_notices')
                ->whereBetween('created_at', [$rangeStartStorage, $rangeEndStorage])
                ->when($f['campus_id'] !== null, fn ($q) => $q->where('campus_id', $f['campus_id']))
                ->count()
            : 0;
        $openTicketsCount = Schema::hasTable('support_tickets')
            ? SupportTicket::query()->whereIn('status', ['OPEN', 'IN_PROGRESS'])->count()
            : 0;
        $totalTicketsInRange = Schema::hasTable('support_tickets')
            ? SupportTicket::query()->whereBetween('created_at', [$rangeStartStorage, $rangeEndStorage])->count()
            : 0;

        // 10. Build daily trend arrays
        $dailyLoginTrend = [];
        $dailyNotifTrend = [];
        foreach ($f['days'] as $d) {
            $label = Carbon::createFromFormat('Y-m-d', $d, self::TZ)->format('d M');
            $dailyLoginTrend[] = [
                'date' => $d,
                'label' => $label,
                'logins' => (int) ($dailyLoginCounts[$d] ?? 0),
                'unique_users' => isset($dailyLoginUsers[$d]) ? count($dailyLoginUsers[$d]) : 0,
                'app_logins' => (int) ($dailyAppLogins[$d] ?? 0),
                'web_logins' => (int) ($dailyWebLogins[$d] ?? 0),
            ];
            $dn = $dailyNotifs[$d] ?? ['total' => 0, 'delivered' => 0, 'failed' => 0];
            $dailyNotifTrend[] = [
                'date' => $d,
                'label' => $label,
                'total' => $dn['total'],
                'delivered' => $dn['delivered'],
                'failed' => $dn['failed'],
            ];
        }

        $eventBreakdown = array_values(array_map(static fn (array $e): array => [
            'event_type' => $e['event_type'],
            'total' => $e['total'],
            'delivered' => $e['delivered'],
            'failed' => $e['failed'],
            'unique_users' => count($e['users']),
        ], $notifByEvent));
        usort($eventBreakdown, static fn (array $a, array $b): int => $b['total'] <=> $a['total']);

        $topRecipients = array_values(array_filter($userRows, static fn (array $r): bool => $r['notifications_received_count'] > 0));
        usort($topRecipients, static fn (array $a, array $b): int => $b['notifications_received_count'] <=> $a['notifications_received_count']);
        $topRecipients = array_slice($topRecipients, 0, 20);

        $pushOffUsers = array_values(array_filter($userRows, static fn (array $r): bool => $r['is_active'] && ! $r['push_enabled']));
        usort($pushOffUsers, static fn (array $a, array $b): int => strcmp($a['campus_code'].$a['name'], $b['campus_code'].$b['name']));

        $wingList = array_values($wingBuckets);
        usort($wingList, static fn (array $a, array $b): int => $b['active_users'] <=> $a['active_users']);

        $roleList = array_values($roleBuckets);
        usort($roleList, static fn (array $a, array $b): int => $b['active_users'] <=> $a['active_users']);

        $fcmConfigured = trim((string) config('services.firebase.credentials_json', '')) !== ''
            || trim((string) config('services.firebase.server_key', '')) !== ''
            || (trim((string) config('services.firebase.project_id', '')) !== '' && trim((string) env('FIREBASE_SERVICE_ACCOUNT_PATH', '')) !== '');

        return [
            'filters' => [
                'date_from' => $f['date_from'],
                'date_to' => $f['date_to'],
                'campus_id' => $f['campus_id'],
                'role' => $f['role'],
                'live_window_minutes' => self::LIVE_WINDOW_MINUTES,
            ],
            'campuses' => $campuses->map(static fn (Campus $c): array => [
                'id' => $c->id,
                'code' => $c->code,
                'name' => $c->short_name ?: $c->name,
            ])->values()->all(),
            'roles' => array_values(array_map(static fn (UserRole $r): array => [
                'value' => $r->value,
                'label' => $r->label(),
            ], array_filter(UserRole::cases(), static fn (UserRole $r): bool => $r !== UserRole::PLATFORM_OWNER))),
            'kpis' => [
                'total_users' => count($userRows),
                'active_users' => $totalActiveUsers,
                'inactive_users' => $totalInactiveUsers,
                'owner_accounts_excluded' => $ownerCount,
                'live_now_users' => $liveNowCount,
                'active_sessions_total' => $activeSessionsTotal,
                'active_tokens_total' => $activeTokensTotal,
                'logged_in_today' => $loggedInTodayCount,
                'not_logged_in_today' => $notLoggedInTodayCount,
                'daily_login_rate_pct' => $totalActiveUsers > 0 ? round(($loggedInTodayCount / $totalActiveUsers) * 100, 1) : 0.0,
                'active_7d_users' => $active7dCount,
                'dormant_7d_users' => $dormant7dCount,
                'never_seen_users' => $neverSeenCount,
                'login_events_in_range' => $loginEventsTotalInRange,
                'login_events_table_ready' => $hasLoginEventsTable,
                'app_installed_users' => $appInstalledCount,
                'app_install_pct' => $totalActiveUsers > 0 ? round(($appInstalledCount / $totalActiveUsers) * 100, 1) : 0.0,
                'push_on_users' => $pushOnCount,
                'push_off_users' => $pushOffCount,
                'push_on_pct' => $totalActiveUsers > 0 ? round(($pushOnCount / $totalActiveUsers) * 100, 1) : 0.0,
                'push_off_pct' => $totalActiveUsers > 0 ? round(($pushOffCount / $totalActiveUsers) * 100, 1) : 0.0,
                'fcm_only_users' => $fcmUsersCount,
                'web_push_only_users' => $webPushOnlyCount,
                'both_push_users' => $bothPushCount,
                'passkey_users' => $passkeyUsersCount,
                'notifications_total' => $totalNotifications,
                'notifications_delivered' => $deliveredCount,
                'notifications_failed' => $failedCount,
                'notifications_queued_or_skipped' => $queuedOrSkippedCount,
                'notifications_unique_recipients' => count($uniqueNotifRecipients),
                'delivery_rate_pct' => $totalNotifications > 0 ? round(($deliveredCount / $totalNotifications) * 100, 1) : 0.0,
                'broadcasts_total' => $broadcastsTotal,
                'broadcasts_sent' => $broadcastsSent,
                'broadcast_recipients_sum' => $broadcastRecipientsSum,
                'broadcast_push_attempted' => $broadcastPushAttempted,
                'broadcast_push_delivered' => $broadcastPushDelivered,
                'teacher_notices_in_range' => $teacherNoticesCount,
                'staff_notices_in_range' => $staffNoticesCount,
                'open_support_tickets' => $openTicketsCount,
                'support_tickets_in_range' => $totalTicketsInRange,
                'fcm_configured' => $fcmConfigured,
            ],
            'charts' => [
                'daily_login_trend' => $dailyLoginTrend,
                'daily_notification_trend' => $dailyNotifTrend,
                'device_breakdown' => [
                    ['key' => 'ANDROID_APP', 'label' => 'Android App', 'count' => $deviceBuckets['ANDROID_APP']],
                    ['key' => 'IOS_APP', 'label' => 'iOS App', 'count' => $deviceBuckets['IOS_APP']],
                    ['key' => 'MOBILE_WEB', 'label' => 'Mobile Web', 'count' => $deviceBuckets['MOBILE_WEB']],
                    ['key' => 'DESKTOP_WEB', 'label' => 'Desktop Web', 'count' => $deviceBuckets['DESKTOP_WEB']],
                    ['key' => 'NO_DEVICE', 'label' => 'No Device / Never Seen', 'count' => $deviceBuckets['NO_DEVICE']],
                ],
                'notification_channels' => array_values(array_map(
                    static fn (string $k, int $v): array => ['key' => $k, 'label' => $k, 'count' => $v],
                    array_keys($notifByChannel),
                    array_values($notifByChannel),
                )),
                'notification_statuses' => array_values(array_map(
                    static fn (string $k, int $v): array => ['key' => $k, 'label' => $k, 'count' => $v],
                    array_keys($notifByStatus),
                    array_values($notifByStatus),
                )),
                'event_breakdown' => array_slice($eventBreakdown, 0, 12),
            ],
            'wing_breakdown' => $wingList,
            'role_breakdown' => $roleList,
            'top_recipients' => $topRecipients,
            'broadcasts' => $broadcastRows,
            'push_off_users' => $pushOffUsers,
            'user_rows' => $userRows,
            'generated_at_ist' => $nowIst->format('d M Y, h:i:s A').' IST',
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function buildOverview(array $params): array
    {
        $snap = $this->buildSnapshot($this->normalizeFilters($params));
        unset($snap['user_rows']);

        return $snap;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function listUsers(array $params): array
    {
        $f = $this->normalizeFilters($params);
        $snap = $this->buildSnapshot($f);
        $rows = $snap['user_rows'];

        $loginFilter = strtoupper(trim((string) ($params['login_status'] ?? 'ALL')));
        $pushFilter = strtoupper(trim((string) ($params['push_status'] ?? 'ALL')));
        $search = strtolower(trim((string) ($params['search'] ?? '')));
        $limit = min(500, max(20, (int) ($params['limit'] ?? 200)));

        $filtered = array_values(array_filter($rows, static function (array $r) use ($loginFilter, $pushFilter, $search): bool {
            if ($loginFilter !== '' && $loginFilter !== 'ALL') {
                $ok = match ($loginFilter) {
                    'LIVE_NOW' => $r['live_now'] === true,
                    'LOGGED_IN_TODAY', 'TODAY' => $r['logged_in_today'] === true,
                    'NOT_LOGGED_IN_TODAY' => $r['is_active'] && ! $r['logged_in_today'],
                    'ACTIVE_7D' => in_array($r['login_status'], ['LIVE_NOW', 'TODAY', 'RECENT_7D'], true),
                    'DORMANT_7D', 'DORMANT' => $r['login_status'] === 'DORMANT',
                    'NEVER_SEEN', 'NEVER' => $r['login_status'] === 'NEVER',
                    'APP_INSTALLED' => $r['app_installed'] === true,
                    'INACTIVE' => ! $r['is_active'],
                    default => $r['login_status'] === $loginFilter,
                };
                if (! $ok) {
                    return false;
                }
            }
            if ($pushFilter !== '' && $pushFilter !== 'ALL') {
                $pOk = match ($pushFilter) {
                    'PUSH_ON' => $r['push_enabled'] === true,
                    'PUSH_OFF' => $r['is_active'] && ! $r['push_enabled'],
                    'FCM_APP' => $r['fcm_devices_count'] > 0,
                    'WEB_ONLY' => $r['web_push_devices_count'] > 0 && $r['fcm_devices_count'] === 0,
                    default => true,
                };
                if (! $pOk) {
                    return false;
                }
            }
            if ($search !== '') {
                $hay = strtolower(implode(' ', array_filter([
                    $r['name'],
                    $r['email'],
                    $r['phone'] ?? '',
                    $r['faculty_code'] ?? '',
                    $r['campus_code'],
                    $r['role'],
                    $r['role_label'],
                    $r['primary_device_label'],
                ])));
                if (! str_contains($hay, $search)) {
                    return false;
                }
            }

            return true;
        }));

        // Sort: Live now first, then Today, then Recent 7d, then Dormant, then Never, then Inactive
        $rank = ['LIVE_NOW' => 0, 'TODAY' => 1, 'RECENT_7D' => 2, 'DORMANT' => 3, 'NEVER' => 4, 'INACTIVE' => 5];
        usort($filtered, static fn (array $a, array $b): int => ($rank[$a['login_status']] ?? 9) <=> ($rank[$b['login_status']] ?? 9)
            ?: strcmp($b['last_seen_at_iso'] ?? '', $a['last_seen_at_iso'] ?? '')
            ?: strcmp($a['name'], $b['name']));

        return [
            'filters' => $snap['filters'],
            'total_matching' => count($filtered),
            'kpis' => $snap['kpis'],
            'users' => array_slice($filtered, 0, $limit),
        ];
    }

    /**
     * Deep single-user inspection drawer data (ZERO secret keys, password hashes, or push tokens!).
     *
     * @return array<string, mixed>
     */
    public function userDetail(int $targetUserId): array
    {
        $u = User::query()
            ->select(['id', 'name', 'email', 'phone', 'role', 'campus_id', 'is_active', 'is_super_admin', 'must_change_password', 'two_factor_otp_enabled', 'created_at'])
            ->with(['campus:id,code,name,short_name'])
            ->findOrFail($targetUserId);

        if ($u->role === UserRole::PLATFORM_OWNER) {
            abort(403, 'Owner account is isolated from tenant user telemetry.');
        }

        $devices = [];
        if (Schema::hasTable('push_subscriptions')) {
            $pushRows = DB::table('push_subscriptions')
                ->where('user_id', $u->id)
                ->select(['id', 'content_encoding', 'user_agent', 'last_used_at', 'created_at'])
                ->orderByDesc('last_used_at')
                ->get();
            foreach ($pushRows as $pr) {
                $dev = self::classifyUserAgent($pr->user_agent ?? null);
                $devices[] = [
                    'id' => (int) $pr->id,
                    'channel' => strtolower((string) ($pr->content_encoding ?? '')) === 'fcm' ? 'FCM_APP' : 'WEB_PUSH',
                    'device_type' => $dev['type'],
                    'device_label' => $dev['label'],
                    'registered_at_ist' => $pr->created_at ? Carbon::parse($pr->created_at)->setTimezone(self::TZ)->format('d M Y, h:i A') : null,
                    'last_used_at_ist' => $pr->last_used_at ? Carbon::parse($pr->last_used_at)->setTimezone(self::TZ)->format('d M Y, h:i A') : null,
                ];
            }
        }

        $sessions = [];
        if (Schema::hasTable('sessions')) {
            $liveCutoffEpoch = now()->subMinutes(self::LIVE_WINDOW_MINUTES)->getTimestamp();
            $sessRows = DB::table('sessions')
                ->where('user_id', $u->id)
                ->select(['last_activity', 'ip_address', 'user_agent'])
                ->orderByDesc('last_activity')
                ->limit(10)
                ->get();
            foreach ($sessRows as $sr) {
                $dev = self::classifyUserAgent($sr->user_agent ?? null);
                $ts = (int) $sr->last_activity;
                $sessions[] = [
                    'type' => 'WEB_SESSION',
                    'device_label' => $dev['label'],
                    'ip_address' => $sr->ip_address ? (string) $sr->ip_address : null,
                    'live_now' => $ts >= $liveCutoffEpoch,
                    'last_activity_ist' => Carbon::createFromTimestamp($ts)->setTimezone(self::TZ)->format('d M Y, h:i A'),
                ];
            }
        }

        $tokens = [];
        if (Schema::hasTable('personal_access_tokens')) {
            $liveCutoffDt = now()->subMinutes(self::LIVE_WINDOW_MINUTES);
            $tokRows = DB::table('personal_access_tokens')
                ->where('tokenable_type', User::class)
                ->where('tokenable_id', $u->id)
                ->select(['id', 'name', 'last_used_at', 'created_at'])
                ->orderByDesc('last_used_at')
                ->limit(10)
                ->get();
            foreach ($tokRows as $tr) {
                $lastRaw = $tr->last_used_at ?: $tr->created_at;
                $lastC = $lastRaw ? Carbon::parse($lastRaw) : null;
                $tokens[] = [
                    'id' => (int) $tr->id,
                    'device_name' => (string) ($tr->name ?? 'API Token'),
                    'live_now' => $lastC !== null && $lastC->greaterThanOrEqualTo($liveCutoffDt),
                    'last_used_at_ist' => $lastC?->copy()->setTimezone(self::TZ)->format('d M Y, h:i A'),
                ];
            }
        }

        $loginHistory = [];
        if (Schema::hasTable('user_login_events')) {
            $evRows = DB::table('user_login_events')
                ->where('user_id', $u->id)
                ->select(['id', 'auth_mode', 'device_type', 'device_label', 'ip_address', 'login_date_ist', 'logged_in_at'])
                ->orderByDesc('logged_in_at')
                ->limit(30)
                ->get();
            foreach ($evRows as $er) {
                $loginHistory[] = [
                    'id' => (int) $er->id,
                    'auth_mode' => (string) $er->auth_mode,
                    'device_type' => (string) $er->device_type,
                    'device_label' => (string) ($er->device_label ?? '—'),
                    'ip_address' => $er->ip_address ? (string) $er->ip_address : null,
                    'logged_in_at_ist' => Carbon::parse($er->logged_in_at)->setTimezone(self::TZ)->format('d M Y, h:i A'),
                ];
            }
        }

        $recentNotifications = [];
        if (Schema::hasTable('notification_logs')) {
            $nRows = DB::table('notification_logs')
                ->where('user_id', $u->id)
                ->select(['id', 'channel', 'event_type', 'status', 'title', 'body', 'error_message', 'sent_at', 'created_at'])
                ->orderByDesc('id')
                ->limit(30)
                ->get();
            foreach ($nRows as $nr) {
                $ts = $nr->sent_at ?: $nr->created_at;
                $recentNotifications[] = [
                    'id' => (int) $nr->id,
                    'channel' => (string) $nr->channel,
                    'event_type' => (string) $nr->event_type,
                    'status' => (string) $nr->status,
                    'title' => (string) $nr->title,
                    'body' => mb_substr((string) ($nr->body ?? ''), 0, 220),
                    'error_message' => $nr->error_message ? (string) $nr->error_message : null,
                    'sent_at_ist' => $ts ? Carbon::parse($ts)->setTimezone(self::TZ)->format('d M Y, h:i A') : null,
                ];
            }
        }

        return [
            'user' => [
                'id' => (int) $u->id,
                'name' => (string) $u->name,
                'email' => (string) $u->email,
                'phone' => $u->phone ? (string) $u->phone : null,
                'role' => $u->role?->value,
                'role_label' => $u->role?->label(),
                'campus_code' => $u->campus?->code ?? 'GLOBAL',
                'campus_name' => $u->campus?->short_name ?? $u->campus?->name ?? 'Global / Unassigned',
                'is_active' => (bool) $u->is_active,
                'must_change_password' => (bool) $u->must_change_password,
                'two_factor_otp_enabled' => (bool) $u->two_factor_otp_enabled,
                'created_at_ist' => $u->created_at?->copy()->setTimezone(self::TZ)->format('d M Y, h:i A'),
            ],
            'push_devices' => $devices,
            'active_sessions' => $sessions,
            'active_tokens' => $tokens,
            'login_history' => $loginHistory,
            'recent_notifications' => $recentNotifications,
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function listNotifications(array $params): array
    {
        $f = $this->normalizeFilters($params);
        $rangeStartStorage = Carbon::createFromFormat('Y-m-d H:i:s', "{$f['date_from']} 00:00:00", self::TZ)
            ->setTimezone((string) config('app.timezone', self::TZ));
        $rangeEndStorage = Carbon::createFromFormat('Y-m-d H:i:s', "{$f['date_to']} 23:59:59", self::TZ)
            ->setTimezone((string) config('app.timezone', self::TZ));

        if (! Schema::hasTable('notification_logs')) {
            return ['total' => 0, 'notifications' => []];
        }

        $channel = strtoupper(trim((string) ($params['channel'] ?? 'ALL')));
        $status = strtoupper(trim((string) ($params['notif_status'] ?? 'ALL')));
        $eventType = strtoupper(trim((string) ($params['event_type'] ?? 'ALL')));
        $search = trim((string) ($params['search'] ?? ''));
        $limit = min(500, max(20, (int) ($params['limit'] ?? 200)));

        $q = DB::table('notification_logs as n')
            ->leftJoin('users as u', 'u.id', '=', 'n.user_id')
            ->leftJoin('campuses as c', 'c.id', '=', 'u.campus_id')
            ->whereBetween('n.created_at', [$rangeStartStorage, $rangeEndStorage])
            ->when($f['campus_id'] !== null, fn ($qb) => $qb->where('u.campus_id', $f['campus_id']))
            ->when($f['role'] !== null, fn ($qb) => $qb->where('u.role', $f['role']))
            ->when($channel !== '' && $channel !== 'ALL', fn ($qb) => $qb->whereRaw('UPPER(n.channel) = ?', [$channel]))
            ->when($status !== '' && $status !== 'ALL', fn ($qb) => $qb->whereRaw('UPPER(n.status) = ?', [$status]))
            ->when($eventType !== '' && $eventType !== 'ALL', fn ($qb) => $qb->whereRaw('UPPER(n.event_type) = ?', [$eventType]));

        if ($search !== '') {
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], strtolower($search));
            $like = '%'.$escaped.'%';
            $q->where(function ($sub) use ($like): void {
                $sub->whereRaw("LOWER(COALESCE(u.name, '')) LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("LOWER(COALESCE(u.email, '')) LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("LOWER(COALESCE(n.title, '')) LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("LOWER(COALESCE(n.recipient, '')) LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("LOWER(COALESCE(n.event_type, '')) LIKE ? ESCAPE '!'", [$like]);
            });
        }

        $total = (clone $q)->count();
        $rows = $q->orderByDesc('n.id')
            ->limit($limit)
            ->get([
                'n.id',
                'n.user_id',
                'u.name as user_name',
                'u.role as user_role',
                'c.code as campus_code',
                'n.channel',
                'n.event_type',
                'n.schedule_date',
                'n.recipient',
                'n.title',
                'n.body',
                'n.status',
                'n.error_message',
                'n.sent_at',
                'n.created_at',
            ]);

        $items = [];
        foreach ($rows as $r) {
            $ts = $r->sent_at ?: $r->created_at;
            $items[] = [
                'id' => (int) $r->id,
                'user_id' => $r->user_id ? (int) $r->user_id : null,
                'user_name' => $r->user_name ? (string) $r->user_name : (string) ($r->recipient ?: 'Unknown'),
                'role' => $r->user_role ? (string) $r->user_role : '—',
                'campus_code' => $r->campus_code ? (string) $r->campus_code : 'GLOBAL',
                'channel' => (string) $r->channel,
                'event_type' => (string) $r->event_type,
                'schedule_date' => $r->schedule_date ? substr((string) $r->schedule_date, 0, 10) : null,
                'recipient' => (string) ($r->recipient ?? ''),
                'title' => (string) $r->title,
                'body_preview' => mb_substr((string) ($r->body ?? ''), 0, 180),
                'status' => (string) $r->status,
                'error_message' => $r->error_message ? mb_substr((string) $r->error_message, 0, 180) : null,
                'sent_at_ist' => $ts ? Carbon::parse($ts)->setTimezone(self::TZ)->format('d M Y, h:i A') : null,
            ];
        }

        return [
            'filters' => $f,
            'total' => $total,
            'notifications' => $items,
        ];
    }

    public static function safeCsvCell(mixed $v): string
    {
        $s = (string) ($v ?? '');
        $trimmed = ltrim($s, " \t\r\n");
        if ($trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@'], true)) {
            return "'".$s;
        }
        if ($s !== '' && in_array($s[0], ["\t", "\r", "\n"], true)) {
            return "'".$s;
        }

        return $s;
    }
}
