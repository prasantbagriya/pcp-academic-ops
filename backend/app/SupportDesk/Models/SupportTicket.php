<?php

declare(strict_types=1);

namespace App\SupportDesk\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Isolated support ticket / bug report model managed exclusively by Technical Owner.
 * Intentionally maintains zero foreign-key coupling with institutional academic tables.
 */
final class SupportTicket extends Model
{
    protected $table = 'support_tickets';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ticket_code',
        'source_type',
        'reporter_user_id',
        'reporter_name',
        'reporter_email',
        'reporter_phone',
        'reporter_role',
        'page_url',
        'error_title',
        'user_message',
        'error_details',
        'technical_context',
        'screenshot_path',
        'screenshot_mime',
        'status',
        'owner_notes',
        'resolved_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reporter_user_id' => 'integer',
            'technical_context' => 'array',
            'resolved_at' => 'datetime',
        ];
    }
}
