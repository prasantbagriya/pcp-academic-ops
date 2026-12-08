<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Models\Faculty;
use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

final class AuthController extends Controller
{
    public function login(LoginRequest $request): JsonResponse
    {
        $identifier = trim($request->validated('identifier'));
        $password = (string) $request->validated('password');
        $deviceName = (string) ($request->validated('device_name') ?: 'web-client');

        $user = User::query()
            ->with(['campus', 'faculty.homeCampus'])
            ->where('email', $identifier)
            ->first();

        if ($user === null) {
            $faculty = Faculty::query()
                ->with('user.campus')
                ->whereRaw('UPPER(faculty_code) = ?', [strtoupper($identifier)])
                ->first();
            $user = $faculty?->user?->loadMissing(['campus', 'faculty.homeCampus']);
        }

        if ($user === null || ! $user->is_active || ! Hash::check($password, (string) $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid credentials or inactive account.',
            ], 401);
        }

        $token = $user->createToken($deviceName, [$user->role->value])->plainTextToken;

        return response()->json([
            'success' => true,
            'data' => [
                'token' => $token,
                'user' => $this->serializeUser($user),
            ],
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user()->loadMissing(['campus', 'faculty.homeCampus']);

        return response()->json([
            'success' => true,
            'data' => [
                'user' => $this->serializeUser($user),
            ],
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()?->currentAccessToken()?->delete();

        return response()->json([
            'success' => true,
            'message' => 'Logged out.',
        ]);
    }

    public function subscribePush(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'endpoint' => ['required', 'url', 'max:1000'],
            'keys.p256dh' => ['nullable', 'string', 'max:512'],
            'keys.auth' => ['nullable', 'string', 'max:512'],
            'content_encoding' => ['nullable', 'string', 'max:32'],
        ]);

        $endpoint = $validated['endpoint'];
        $subscription = PushSubscription::query()->updateOrCreate(
            ['endpoint_hash' => hash('sha256', $endpoint)],
            [
                'user_id' => $request->user()->id,
                'endpoint' => $endpoint,
                'public_key' => $validated['keys']['p256dh'] ?? null,
                'auth_token' => $validated['keys']['auth'] ?? null,
                'content_encoding' => $validated['content_encoding'] ?? 'aes128gcm',
                'user_agent' => substr((string) $request->userAgent(), 0, 255),
                'last_used_at' => now(),
            ],
        );

        return response()->json([
            'success' => true,
            'data' => ['id' => $subscription->id],
        ], 201);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeUser(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'role' => $user->role->value,
            'role_label' => $user->role->label(),
            'campus' => $user->campus ? [
                'id' => $user->campus->id,
                'code' => $user->campus->code,
                'name' => $user->campus->name,
            ] : null,
            'faculty' => $user->faculty ? [
                'id' => $user->faculty->id,
                'emp_code' => $user->faculty->emp_code,
                'faculty_code' => $user->faculty->faculty_code,
                'name' => $user->faculty->name,
                'subject' => $user->faculty->subject,
                'home_campus_code' => $user->faculty->homeCampus?->code,
            ] : null,
        ];
    }
}
