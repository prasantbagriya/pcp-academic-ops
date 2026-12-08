<?php

declare(strict_types=1);

namespace App\Enums;

enum UserRole: string
{
    case ADMIN_HEAD = 'ADMIN_HEAD';
    case SCHEDULER = 'SCHEDULER';
    case FLOOR_INCHARGE = 'FLOOR_INCHARGE';
    case TEACHER = 'TEACHER';

    public function label(): string
    {
        return match ($this) {
            self::ADMIN_HEAD => 'Super Admin / Academic Head',
            self::SCHEDULER => 'Academic Scheduler',
            self::FLOOR_INCHARGE => 'Floor / House Manager',
            self::TEACHER => 'Teacher (Faculty)',
        };
    }
}
