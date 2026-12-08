<?php

declare(strict_types=1);

namespace App\Enums;

enum NotificationChannel: string
{
    case WEB_PUSH = 'WEB_PUSH';
    case WHATSAPP = 'WHATSAPP';
}
