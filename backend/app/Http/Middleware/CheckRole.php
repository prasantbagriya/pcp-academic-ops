<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class CheckRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if (! $user || ! $user->is_active) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated or inactive account.',
            ], 401);
        }

        if ($roles !== [] && ! in_array($user->role->value, $roles, true) && ! ($user->is_super_admin && in_array('ADMIN_HEAD', $roles, true))) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: insufficient role permissions.',
            ], 403);
        }

        return $next($request);
    }
}
