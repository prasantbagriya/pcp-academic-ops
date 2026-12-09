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
    public const OWNER_NAME = 'Prasant Bagriya';

    public const OWNER_PHONE = '7877217768';

    public const OWNER_EMAIL = 'prasant@support.pcp';

    public const OWNER_DEFAULT_PASSWORD = 'Prasant@7877';

    /**
     * Provision or retrieve the isolated Technical Support Owner login.
     * Completely separate from institutional Admin Head / school staff lists.
     */
    public function ensureOwnerAccount(): User
    {
        $ownerEmail = trim((string) env('SUPPORT_OWNER_EMAIL', self::OWNER_EMAIL)) ?: self::OWNER_EMAIL;
        $ownerPhone = trim((string) env('SUPPORT_OWNER_PHONE', self::OWNER_PHONE)) ?: self::OWNER_PHONE;
        $ownerPassword = (string) env('SUPPORT_OWNER_PASSWORD', self::OWNER_DEFAULT_PASSWORD);

        $existing = User::query()
            ->where('email', $ownerEmail)
            ->orWhere('role', UserRole::PLATFORM_OWNER->value)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $owner = new User([
            'name' => self::OWNER_NAME,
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
            $ext = strtolower($file->getClientOriginalExtension() ?: 'png');
            if (! in_array($ext, ['png', 'jpg', 'jpeg', 'webp'], true)) {
                $ext = 'png';
            }
            $relPath = 'support-screenshots/'.now('Asia/Kolkata')->format('Y-m').'/'.Str::random(24).".{$ext}";
            Storage::disk('local')->put($relPath, (string) file_get_contents($file->getRealPath()));
            $screenshotPath = $relPath;
            $screenshotMime = $file->getMimeType() ?: 'image/png';
        } elseif (! empty($validated['screenshot_data_url']) && is_string($validated['screenshot_data_url'])) {
            if (preg_match('/^data:(image\/(?:png|jpeg|jpg|webp));base64,(.+)$/i', $validated['screenshot_data_url'], $m) === 1) {
                $binary = base64_decode($m[2], true);
                if (is_string($binary) && strlen($binary) <= 5 * 1024 * 1024) {
                    $mime = strtolower($m[1]);
                    $ext = match ($mime) {
                        'image/jpeg', 'image/jpg' => 'jpg',
                        'image/webp' => 'webp',
                        default => 'png',
                    };
                    $relPath = 'support-screenshots/'.now('Asia/Kolkata')->format('Y-m').'/'.Str::random(24).".{$ext}";
                    Storage::disk('local')->put($relPath, $binary);
                    $screenshotPath = $relPath;
                    $screenshotMime = $mime;
                }
            }
        }

        $code = 'BUG-'.now('Asia/Kolkata')->format('ymd').'-'.strtoupper(Str::random(4));

        $contextRaw = $validated['technical_context'] ?? null;
        if (is_string($contextRaw) && $contextRaw !== '') {
            $decoded = json_decode($contextRaw, true);
            $context = is_array($decoded) ? $decoded : ['raw' => $contextRaw];
        } elseif (is_array($contextRaw)) {
            $context = $contextRaw;
        } else {
            $context = null;
        }

        return SupportTicket::query()->create([
            'ticket_code' => $code,
            'source_type' => $validated['source_type'] ?? 'RUNTIME_BUG',
            'reporter_user_id' => $reporter?->id,
            'reporter_name' => $reporter?->name ?? ($validated['reporter_name'] ?? 'Guest User'),
            'reporter_email' => $reporter?->email ?? ($validated['reporter_email'] ?? null),
            'reporter_phone' => $reporter?->phone ?? ($validated['reporter_phone'] ?? null),
            'reporter_role' => $reporter?->role?->value ?? 'GUEST',
            'page_url' => $validated['page_url'] ?? null,
            'error_title' => $validated['error_title'],
            'user_message' => $validated['user_message'] ?? null,
            'error_details' => $validated['error_details'] ?? null,
            'technical_context' => $context,
            'screenshot_path' => $screenshotPath,
            'screenshot_mime' => $screenshotMime,
            'status' => 'OPEN',
        ]);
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
        return [
            'name' => self::OWNER_NAME,
            'phone' => self::OWNER_PHONE,
            'whatsapp_number' => '91'.self::OWNER_PHONE,
        ];
    }
}
