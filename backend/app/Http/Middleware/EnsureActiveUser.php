<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureActiveUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || ! $user->is_active) {
            $user?->currentAccessToken()?->delete();
            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            return response()->json([
                'success' => false,
                'message' => 'Your account is deactivated or not yet activated by Admin.',
            ], 401);
        }

        // Enforce must_change_password server-side so callers cannot bypass the UI modal via direct API requests.
        if (
            (bool) ($user->must_change_password ?? false)
            && ! $request->is(
                'api/v1/auth/me',
                'api/v1/auth/change-password',
                'api/v1/auth/logout',
                'api/v1/auth/client-config',
                'api/v1/profile/deletion-request',
                'api/v1/support-desk/tickets',
            )
        ) {
            $minLen = max(8, (int) config('auth.min_password_length', 12));

            return response()->json([
                'success' => false,
                'code' => 'PASSWORD_CHANGE_REQUIRED',
                'message' => "Password change required before accessing this resource. Please set a new password with at least {$minLen} characters.",
            ], 403);
        }

        return $next($request);
    }
}
