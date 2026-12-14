<?php

declare(strict_types=1);

namespace App\Enums;

enum PublicationStage: string
{
    case DRAFT = 'DRAFT';
    case TARGET_5PM = 'TARGET_5PM';
    case FINAL_10PM = 'FINAL_10PM';
    case MORNING_EMERGENCY = 'MORNING_EMERGENCY';
    case SCHEDULED_RELEASE = 'SCHEDULED_RELEASE';
    case MANUAL_UPDATE = 'MANUAL_UPDATE';
}
