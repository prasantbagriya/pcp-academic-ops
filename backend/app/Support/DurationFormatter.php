<?php

declare(strict_types=1);

namespace App\Support;

final class DurationFormatter
{
    /**
     * Format duration cleanly: strictly in minutes ('45m', '0m') when under 60 minutes,
     * and in clean hours ('1.5h', '8h') once >= 60 minutes.
     */
    public static function formatMinutes(int|float $minutes): string
    {
        $mins = (int) round((float) $minutes);
        if ($mins === 0) {
            return '0m';
        }
        if (abs($mins) < 60) {
            return "{$mins}m";
        }

        $hours = round($mins / 60, 2);
        $formatted = rtrim(rtrim(number_format($hours, 2, '.', ''), '0'), '.');

        return "{$formatted}h";
    }

    public static function formatHours(int|float $hours): string
    {
        return self::formatMinutes((int) round(((float) $hours) * 60));
    }
}
