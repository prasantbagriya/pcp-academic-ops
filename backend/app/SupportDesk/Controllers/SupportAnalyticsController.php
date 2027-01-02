<?php

declare(strict_types=1);

namespace App\SupportDesk\Controllers;

use App\Http\Controllers\Controller;
use App\SupportDesk\Services\SupportAnalyticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class SupportAnalyticsController extends Controller
{
    public function __construct(
        private readonly SupportAnalyticsService $analytics,
    ) {}

    public function overview(Request $request): JsonResponse
    {
        if (! $request->user()?->isSupportOwner()) {
            return $this->forbidden();
        }

        return response()->json([
            'success' => true,
            'data' => $this->analytics->buildOverview($request->query()),
        ]);
    }

    public function users(Request $request): JsonResponse
    {
        if (! $request->user()?->isSupportOwner()) {
            return $this->forbidden();
        }

        return response()->json([
            'success' => true,
            'data' => $this->analytics->listUsers($request->query()),
        ]);
    }

    public function userDetail(Request $request, int $targetUser): JsonResponse
    {
        if (! $request->user()?->isSupportOwner()) {
            return $this->forbidden();
        }

        return response()->json([
            'success' => true,
            'data' => $this->analytics->userDetail($targetUser),
        ]);
    }

    public function notifications(Request $request): JsonResponse
    {
        if (! $request->user()?->isSupportOwner()) {
            return $this->forbidden();
        }

        return response()->json([
            'success' => true,
            'data' => $this->analytics->listNotifications($request->query()),
        ]);
    }

    public function exportCsv(Request $request): StreamedResponse|JsonResponse
    {
        if (! $request->user()?->isSupportOwner()) {
            return $this->forbidden();
        }

        $type = strtolower(trim((string) $request->query('type', 'users')));
        $params = $request->query();
        $safe = static fn (mixed $v): string => SupportAnalyticsService::safeCsvCell($v);

        if ($type === 'notifications') {
            $data = $this->analytics->listNotifications(array_merge($params, ['limit' => 500]));
            $filename = "support_notifications_{$data['filters']['date_from']}_to_{$data['filters']['date_to']}.csv";

            return response()->streamDownload(function () use ($data, $safe): void {
                $out = fopen('php://output', 'w');
                if ($out === false) {
                    return;
                }
                fputcsv($out, ['ID', 'Sent At (IST)', 'User', 'Role', 'Wing', 'Channel', 'Event Type', 'Status', 'Title', 'Recipient', 'Error']);
                foreach ($data['notifications'] as $r) {
                    fputcsv($out, [
                        $r['id'],
                        $safe($r['sent_at_ist']),
                        $safe($r['user_name']),
                        $safe($r['role']),
                        $safe($r['campus_code']),
                        $safe($r['channel']),
                        $safe($r['event_type']),
                        $safe($r['status']),
                        $safe($r['title']),
                        $safe($r['recipient']),
                        $safe($r['error_message']),
                    ]);
                }
                fclose($out);
            }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        if ($type === 'push_off') {
            $params['push_status'] = 'PUSH_OFF';
        }
        $data = $this->analytics->listUsers(array_merge($params, ['limit' => 500]));
        $label = $type === 'push_off' ? 'support_push_off_users' : 'support_users_activity';
        $filename = "{$label}_{$data['filters']['date_from']}_to_{$data['filters']['date_to']}.csv";

        return response()->streamDownload(function () use ($data, $safe): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fputcsv($out, ['ID', 'Name', 'Faculty Code', 'Email', 'Phone', 'Role', 'Wing', 'Account Active', 'Login Status', 'Live Now', 'Logged In Today', 'Last Seen (IST)', 'Last Login (IST)', 'Logins (Range)', 'Login Days', 'Device', 'App Installed', 'Push Enabled', 'FCM Devices', 'Web Push Devices', 'Passkeys', 'Active Sessions', 'Active Tokens', 'Notifs Received', 'Notifs Failed']);
            foreach ($data['users'] as $r) {
                fputcsv($out, [
                    $r['id'],
                    $safe($r['name']),
                    $safe($r['faculty_code']),
                    $safe($r['email']),
                    $safe($r['phone']),
                    $safe($r['role_label']),
                    $safe($r['campus_code']),
                    $r['is_active'] ? 'YES' : 'NO',
                    $safe($r['login_status']),
                    $r['live_now'] ? 'YES' : 'NO',
                    $r['logged_in_today'] ? 'YES' : 'NO',
                    $safe($r['last_seen_at_ist']),
                    $safe($r['last_login_at_ist']),
                    $r['logins_in_range'],
                    $r['login_days_in_range'],
                    $safe($r['primary_device_label']),
                    $r['app_installed'] ? 'YES' : 'NO',
                    $r['push_enabled'] ? 'YES' : 'NO',
                    $r['fcm_devices_count'],
                    $r['web_push_devices_count'],
                    $r['passkeys_count'],
                    $r['active_sessions_count'],
                    $r['active_tokens_count'],
                    $r['notifications_received_count'],
                    $r['notifications_failed_count'],
                ]);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function forbidden(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Forbidden: isolated owner credentials required.',
        ], 403);
    }
}
