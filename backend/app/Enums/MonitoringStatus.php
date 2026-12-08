<?php

declare(strict_types=1);

namespace App\Enums;

enum MonitoringStatus: string
{
    case HELD = 'HELD';
    case NAHI_HUA = 'NAHI_HUA';
    case CHHUTTI = 'CHHUTTI';
    case CANCELLED = 'CANCELLED';
}
