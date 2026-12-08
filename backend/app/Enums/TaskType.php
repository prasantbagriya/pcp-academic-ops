<?php

declare(strict_types=1);

namespace App\Enums;

enum TaskType: string
{
    case OFFLINE_CLASS = 'OFFLINE_CLASS';
    case DOUBT_CLEARING = 'DOUBT_CLEARING';
    case SMDP = 'SMDP';
    case VIDEO_RECORDING = 'VIDEO_RECORDING';
    case OTHER_DUTY = 'OTHER_DUTY';
    case SELF_REPORTING = 'SELF_REPORTING';
    case TRANSIT = 'TRANSIT';
    case LUNCH_BREAK = 'LUNCH_BREAK';

    public function label(): string
    {
        return match ($this) {
            self::OFFLINE_CLASS => 'Offline Class',
            self::DOUBT_CLEARING => 'Doubt Clearing (DC)',
            self::SMDP => 'SMDP',
            self::VIDEO_RECORDING => 'Video Recording',
            self::OTHER_DUTY => 'Other Duty',
            self::SELF_REPORTING => 'Self Reporting (SR)',
            self::TRANSIT => 'Transit / Campus Travel',
            self::LUNCH_BREAK => 'Lunch / Break',
        };
    }

    /**
     * Overlap precedence confirmed in PCP_Taskwise_Duty_Hours:
     * Class > Recording > DC > SMDP > Other.
     */
    public function priorityRank(): int
    {
        return match ($this) {
            self::OFFLINE_CLASS => 1,
            self::VIDEO_RECORDING => 2,
            self::DOUBT_CLEARING => 3,
            self::SMDP => 4,
            self::OTHER_DUTY => 5,
            self::TRANSIT => 6,
            self::SELF_REPORTING => 7,
            self::LUNCH_BREAK => 99,
        };
    }

    public function isOcsGridTask(): bool
    {
        return $this === self::OFFLINE_CLASS || $this === self::VIDEO_RECORDING;
    }

    public function countsTowardDutyHours(): bool
    {
        return $this !== self::LUNCH_BREAK;
    }

    /**
     * Normalize legacy free-text Excel Task/Batch/Room descriptions into canonical TaskType.
     * Incorporates finalized rules:
     * - STUDIO + RECORDING (e.g. ALP) -> VIDEO_RECORDING
     * - AUXILIARY CLASS (e.g. HPM, MSC) -> OFFLINE_CLASS
     */
    public static function fromLegacy(?string $rawTask, ?string $rawBatchOrContext = null, ?string $rawRoom = null): self
    {
        $task = strtoupper(trim((string) $rawTask));
        $context = strtoupper(trim((string) $rawBatchOrContext.' '.(string) $rawRoom));

        if ($task === '' && $context === '') {
            return self::OTHER_DUTY;
        }

        if (str_contains($task, 'RECORD') || str_contains($context, 'RECORDING') || str_contains($context, 'STUDIO')) {
            if (! str_contains($task, 'DC') && ! str_contains($task, 'DOUBT')) {
                return self::VIDEO_RECORDING;
            }
        }

        if (str_contains($context, 'AUXILIARY') || str_contains($task, 'AUXILIARY')) {
            return self::OFFLINE_CLASS;
        }

        if (str_contains($task, 'LUNCH') || str_contains($task, 'BREAK')) {
            return self::LUNCH_BREAK;
        }

        if (str_contains($task, 'TRANSIT') || str_contains($task, 'TRANSIST') || str_contains($context, 'TRANSIT')) {
            return self::TRANSIT;
        }

        if ($task === 'SR' || str_contains($task, 'SELF REPORT')) {
            return self::SELF_REPORTING;
        }

        if ($task === 'SMDP' || str_contains($task, 'SMDP')) {
            return self::SMDP;
        }

        if ($task === 'DC' || str_contains($task, 'DOUBT') || str_starts_with($task, 'DC ')) {
            return self::DOUBT_CLEARING;
        }

        if (
            str_contains($task, 'OFFLINE')
            || str_contains($task, 'OFLINE')
            || str_contains($task, 'CLASS')
            || str_contains($task, 'IOQM')
        ) {
            return self::OFFLINE_CLASS;
        }

        return self::OTHER_DUTY;
    }
}
