<?php

declare(strict_types=1);

namespace App\Enums;

enum HuiActivity: string
{
    case AS_SCHEDULED = 'AS_SCHEDULED';
    case TEST = 'TEST';
    case SELF_STUDY = 'SELF_STUDY';
    case ARRANGEMENT = 'ARRANGEMENT';
    case OTHER = 'OTHER';
}
