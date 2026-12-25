<?php

declare(strict_types=1);

namespace App\SupportDesk\Services;

use App\Enums\UserRole;
use App\Models\User;
use App\SupportDesk\Models\SupportTicket;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class SupportDeskService
{
    public const OWNER_NAME = 'Technical Support';

    public const OWNER_PHONE = '';

    public const OWNER_EMAIL = 'support@example.com';

    /**
     * Provision or retrieve the isolated Technical Support Owner login.
     * Completely separate from institutional Admin Head / school staff lists.
     */
    public function ensureOwnerAccount(): User
    {
        $ownerEmail = trim((string) config('services.support_desk.owner_email', self::OWNER_EMAIL)) ?: self::OWNER_EMAIL;
        $ownerPhone = preg_replace('/\D+/', '', (string) config('services.support_desk.owner_phone', self::OWNER_PHONE)) ?: null;
        $ownerName = trim((string) config('services.support_desk.owner_name', self::OWNER_NAME)) ?: self::OWNER_NAME;
        $ownerPassword = trim((string) config('services.support_desk.owner_password', ''));

        $existing = User::query()
            ->where('email', $ownerEmail)
            ->orWhere('role', UserRole::PLATFORM_OWNER->value)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        if ($ownerPassword === '') {
            if (app()->environment('production')) {
                throw new \RuntimeException('SUPPORT_OWNER_PASSWORD must be configured before provisioning the Support Owner account.');
            }
            $ownerPassword = Str::password(24);
        }

        $owner = new User([
            'name' => $ownerName,
            'email' => $ownerEmail,
            'phone' => $ownerPhone,
            'password' => $ownerPassword,
            'department' => 'Platform Engineering',
        ]);
        $owner->role = UserRole::PLATFORM_OWNER;
        $owner->is_super_admin = false;
        $owner->is_active = true;
        $owner->designation = 'Technical Support Owner';
        $owner->save();

        return $owner;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function createTicket(Request $request, array $validated, ?User $reporter): SupportTicket
    {
        $screenshotPath = null;
        $screenshotMime = null;

        if ($request->hasFile('screenshot') && $request->file('screenshot')?->isValid()) {
            $file = $request->file('screenshot');
            $binary = (string) file_get_contents($file->getRealPath());
            $imgInfo = $binary !== '' ? @getimagesizefromstring($binary) : false;
            $allowedImgTypes = [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP];
            if (is_array($imgInfo) && ($imgInfo[0] ?? 0) > 0 && ($imgInfo[1] ?? 0) > 0 && in_array($imgInfo[2] ?? 0, $allowedImgTypes, true) && strlen($binary) <= 5 * 1024 * 1024) {
                $ext = match ($imgInfo[2]) {
                    IMAGETYPE_JPEG => 'jpg',
                    IMAGETYPE_WEBP => 'webp',
                    default => 'png',
                };
                $mime = (string) ($imgInfo['mime'] ?? match ($ext) {
                    'jpg' => 'image/jpeg',
                    'webp' => 'image/webp',
                    default => 'image/png',
                });
                $relPath = 'support-screenshots/'.now('Asia/Kolkata')->format('Y-m').'/'.Str::random(24).".{$ext}";
                Storage::disk('local')->put($relPath, $binary);
                $screenshotPath = $relPath;
                $screenshotMime = $mime;
            }
        } elseif (! empty($validated['screenshot_data_url']) && is_string($validated['screenshot_data_url'])) {
            if (preg_match('/^data:(image\/(?:png|jpeg|jpg|webp));base64,(.+)$/i', $validated['screenshot_data_url'], $m) === 1) {
                $binary = base64_decode($m[2], true);
                if (is_string($binary) && $binary !== '' && strlen($binary) <= 5 * 1024 * 1024) {
                    $imgInfo = @getimagesizefromstring($binary);
                    $allowedImgTypes = [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP];
                    if (is_array($imgInfo) && in_array($imgInfo[2] ?? 0, $allowedImgTypes, true)) {
                        $mime = (string) ($imgInfo['mime'] ?? strtolower($m[1]));
                        $ext = match ($imgInfo[2]) {
                            IMAGETYPE_JPEG => 'jpg',
                            IMAGETYPE_WEBP => 'webp',
                            default => 'png',
                        };
                        $relPath = 'support-screenshots/'.now('Asia/Kolkata')->format('Y-m').'/'.Str::random(24).".{$ext}";
                        Storage::disk('local')->put($relPath, $binary);
                        $screenshotPath = $relPath;
                        $screenshotMime = $mime;
                    }
                }
            }
        }

        $code = 'BUG-'.now('Asia/Kolkata')->format('ymd').'-'.strtoupper(Str::random(4));

        $contextRaw = $validated['technical_context'] ?? null;
        if (is_string($contextRaw) && $contextRaw !== '') {
            $decoded = json_decode($contextRaw, true);
            $context = is_array($decoded) ? $this->allowlistTelemetryContext($decoded) : null;
        } elseif (is_array($contextRaw)) {
            $context = $this->allowlistTelemetryContext($contextRaw);
        } else {
            $context = null;
        }

        $safePageUrl = isset($validated['page_url'])
            ? $this->redactTelemetryText($this->stripQueryAndHash((string) $validated['page_url']))
            : null;

        return SupportTicket::query()->create([
            'ticket_code' => $code,
            'source_type' => $validated['source_type'] ?? 'RUNTIME_BUG',
            'reporter_user_id' => $reporter?->id,
            'reporter_name' => $reporter?->name ?? ($validated['reporter_name'] ?? 'Guest User'),
            'reporter_email' => $reporter?->email ?? ($validated['reporter_email'] ?? null),
            'reporter_phone' => $reporter?->phone ?? ($validated['reporter_phone'] ?? null),
            'reporter_role' => $reporter?->role?->value ?? 'GUEST',
            'page_url' => $safePageUrl,
            'error_title' => $this->redactTelemetryText((string) $validated['error_title']),
            'user_message' => isset($validated['user_message']) ? $this->redactTelemetryText((string) $validated['user_message']) : null,
            'error_details' => isset($validated['error_details']) ? $this->redactTelemetryText((string) $validated['error_details']) : null,
            'technical_context' => $context !== [] ? $context : null,
            'screenshot_path' => $screenshotPath,
            'screenshot_mime' => $screenshotMime,
            'status' => 'OPEN',
        ]);
    }

    private function stripQueryAndHash(string $url): string
    {
        return (string) (preg_split('/[?#]/', $url, 2)[0] ?? $url);
    }

    private function redactTelemetryText(string $text): string
    {
        $keyPattern = 'token|access[_-]?token|refresh[_-]?token|id[_-]?token|firebase[_-]?id[_-]?token|bearer[_-]?token|auth[_-]?token|csrf[_-]?token|xsrf[_-]?token|otp|password|current[_-]?password|new[_-]?password|password[_-]?confirmation|secret|client[_-]?secret|secret[_-]?key|private[_-]?key|api[_-]?key|x[_-]?api[_-]?key|api[_-]?token|session[_-]?id|authorization|cookie|set[_-]?cookie';

        // Redact Bearer / Basic / Digest authorization scheme values
        $clean = (string) preg_replace('/\b(Bearer|Basic|Digest)\s+[A-Za-z0-9\-._~+\/|=:]+/i', '$1 [REDACTED]', $text);
        // Redact unquoted Authorization / Cookie / Set-Cookie header lines
        $clean = (string) preg_replace('/\b(Authorization|Proxy-Authorization|Cookie|Set-Cookie|X-API-Key)\s*:\s*[^\r\n]+/i', '$1: [REDACTED]', $clean);
        // Redact JSON-style "key": "value"
        $clean = (string) preg_replace(
            '/("?(?:'.$keyPattern.')"?\s*:\s*")([^"]*)(")/i',
            '$1[REDACTED]$3',
            $clean,
        );

        // Redact query/form-style key=value (including camelCase, kebab-case, snake_case)
        return (string) preg_replace(
            '/(^|[?&;\s"\'])('.$keyPattern.')=([^&\s"\']+)/i',
            '$1$2=[REDACTED]',
            $clean,
        );
    }

    /**
     * Collect strictly allowlisted non-secret telemetry fields instead of storing arbitrary keys.
     *
     * @param  array<mixed>  $value
     * @return array<string, int|float|bool|string>
     */
    private function allowlistTelemetryContext(array $value): array
    {
        $allowedKeys = ['kind', 'source', 'status', 'endpoint', 'filename', 'lineno', 'colno', 'userAgent', 'viewport', 'mailbox_email', 'thread_id'];
        $out = [];

        foreach ($allowedKeys as $key) {
            if (! array_key_exists($key, $value)) {
                continue;
            }
            $val = $value[$key];
            if (is_int($val) || is_float($val) || is_bool($val)) {
                $out[$key] = $val;
            } elseif (is_string($val)) {
                $cleaned = in_array($key, ['endpoint', 'filename'], true)
                    ? $this->stripQueryAndHash($val)
                    : $val;
                $out[$key] = mb_substr($this->redactTelemetryText($cleaned), 0, 300);
            }
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeTicket(SupportTicket $ticket): array
    {
        return [
            'id' => $ticket->id,
            'ticket_code' => $ticket->ticket_code,
            'source_type' => $ticket->source_type,
            'reporter_user_id' => $ticket->reporter_user_id,
            'reporter_name' => $ticket->reporter_name,
            'reporter_email' => $ticket->reporter_email,
            'reporter_phone' => $ticket->reporter_phone,
            'reporter_role' => $ticket->reporter_role,
            'page_url' => $ticket->page_url,
            'error_title' => $ticket->error_title,
            'user_message' => $ticket->user_message,
            'error_details' => $ticket->error_details,
            'technical_context' => $ticket->technical_context,
            'has_screenshot' => $ticket->screenshot_path !== null,
            'status' => $ticket->status,
            'owner_notes' => $ticket->owner_notes,
            'resolved_at' => $ticket->resolved_at?->toIso8601String(),
            'created_at' => $ticket->created_at?->toIso8601String(),
            'updated_at' => $ticket->updated_at?->toIso8601String(),
        ];
    }

    public function readScreenshotDataUrl(SupportTicket $ticket): ?string
    {
        if (! $ticket->screenshot_path || ! Storage::disk('local')->exists($ticket->screenshot_path)) {
            return null;
        }

        $bytes = Storage::disk('local')->get($ticket->screenshot_path);
        $mime = $ticket->screenshot_mime ?: 'image/png';

        return "data:{$mime};base64,".base64_encode($bytes);
    }

    public function deleteTicket(SupportTicket $ticket): void
    {
        if ($ticket->screenshot_path && Storage::disk('local')->exists($ticket->screenshot_path)) {
            Storage::disk('local')->delete($ticket->screenshot_path);
        }
        $ticket->delete();
    }

    /**
     * Contact details strictly returned AFTER a user submits a bug report or enquiry.
     *
     * @return array{name: string, phone: string, whatsapp_number: string}
     */
    public function ownerContactCard(): array
    {
        $name = trim((string) config('services.support_desk.owner_name', self::OWNER_NAME)) ?: self::OWNER_NAME;
        $phone = preg_replace('/\D+/', '', (string) config('services.support_desk.owner_phone', self::OWNER_PHONE)) ?: '';
        $waPhone = strlen($phone) === 10 ? '91'.$phone : $phone;

        return [
            'name' => $name,
            'phone' => $phone,
            'whatsapp_number' => $waPhone,
        ];
    }
}
