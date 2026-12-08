<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class CheckPermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = $request->user();

        if (! $user || ! $user->is_active) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated or inactive account.',
            ], 401);
        }

        if ($permissions !== [] && ! $user->hasPermission(...$permissions)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: you do not have access to this module.',
            ], 403);
        }

        return $next($request);
    }
}
