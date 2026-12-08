<?php

declare(strict_types=1);

namespace App\Enums;

enum ObjectionStatus: string
{
    case PENDING_AH = 'PENDING_AH';
    case CCTV_VERIFIED_APPROVED = 'CCTV_VERIFIED_APPROVED';
    case CCTV_VERIFIED_REJECTED = 'CCTV_VERIFIED_REJECTED';
    case AUTO_ACCEPTED = 'AUTO_ACCEPTED';
}
