<?php

declare(strict_types=1);

namespace App\Enums;

enum UserRole: string
{
    case ADMIN_HEAD = 'ADMIN_HEAD';
    case ACADEMIC_HEAD = 'ACADEMIC_HEAD';
    case SCHEDULER = 'SCHEDULER';
    case BUILDING_INCHARGE = 'BUILDING_INCHARGE';
    case FLOOR_INCHARGE = 'FLOOR_INCHARGE';
    case TEACHER = 'TEACHER';
    case QA_MANAGER = 'QA_MANAGER';
    case CA_ACCOUNTS = 'CA_ACCOUNTS';
    case PLATFORM_OWNER = 'PLATFORM_OWNER';

    public function label(): string
    {
        return match ($this) {
            self::ADMIN_HEAD => 'Super Admin (All Wings)',
            self::ACADEMIC_HEAD => 'Academic Head (Wing Head)',
            self::SCHEDULER => 'Academic Scheduler',
            self::BUILDING_INCHARGE => 'Building Incharge',
            self::FLOOR_INCHARGE => 'Floor / House Manager',
            self::TEACHER => 'Teacher (Faculty)',
            self::QA_MANAGER => 'Q & A Manager (Question Papers)',
            self::CA_ACCOUNTS => 'CA / Accounts (Payroll & CL)',
            self::PLATFORM_OWNER => 'Technical Support Owner',
        };
    }
}
