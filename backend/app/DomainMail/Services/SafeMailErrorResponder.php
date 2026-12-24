<?php

declare(strict_types=1);

namespace App\DomainMail\Services;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;

final class SafeMailErrorResponder
{
    /**
     * Log redacted server-side exception details and return a generic client error message
     * so internal hostnames, socket errors, credentials, or mail server banners never leak.
     *
     * @param  array<string, mixed>|null  $data
     */
    public static function respond(
        \Throwable $e,
        string $action,
        ?int $mailboxId,
        string $clientMessage,
        int $status = 422,
        ?array $data = null,
    ): JsonResponse {
        Log::warning('domain_mail_operation_failed', [
            'action' => $action,
            'mailbox_id' => $mailboxId,
            'exception' => $e::class,
            'error_code' => $e->getCode(),
            'summary' => self::redact($e->getMessage()),
        ]);

        $payload = [
            'success' => false,
            'message' => $clientMessage,
        ];
        if ($data !== null) {
            $payload['data'] = $data;
        }

        return response()->json($payload, $status);
    }

    private static function redact(string $message): string
    {
        $snippet = substr(trim($message), 0, 500);
        if ($snippet === '') {
            return '';
        }

        // Redact Bearer tokens BEFORE generic key[:=]value pairs so "Authorization: Bearer <jwt>"
        // never stops after replacing only the word "Bearer".
        $redacted = preg_replace(
            '/(?i)\bBearer\s+[A-Za-z0-9\-._~+\/=]+/',
            'Bearer [REDACTED]',
            $snippet,
        );
        $redacted = preg_replace(
            '/(?i)\b(password|passwd|pass|pwd|token|refresh_?token|access_?token|id_?token|client_?secret|secret|api_?key|authorization|cookie)\b\s*[:=]\s*[^\s,;]+/',
            '$1=[REDACTED]',
            is_string($redacted) ? $redacted : $snippet,
        );

        return is_string($redacted) ? $redacted : '[REDACTED]';
    }
}
