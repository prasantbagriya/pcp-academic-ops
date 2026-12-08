<?php

declare(strict_types=1);

namespace App\Enums;

enum UserRole: string
{
    case ADMIN_HEAD = 'ADMIN_HEAD';
    case FLOOR_INCHARGE = 'FLOOR_INCHARGE';
    case TEACHER = 'TEACHER';

    public function label(): string
    {
        return match ($this) {
            self::ADMIN_HEAD => 'Admin / Academic Head',
            self::FLOOR_INCHARGE => 'Floor Incharge',
            self::TEACHER => 'Teacher (Faculty)',
        };
    }
}
