<?php

declare(strict_types=1);

namespace App\Support;

final class RoomFloorResolver
{
    /**
     * Deterministic building + room -> [floor_number, floor_label] mapping aligned with official OCS PDFs.
     *
     * @return array{floor_number: int, floor_label: string}
     */
    public static function resolve(?string $buildingCode, ?string $roomNo): array
    {
        $bld = strtoupper(trim((string) $buildingCode));
        $room = strtoupper(trim((string) $roomNo));

        if ($room === '' || in_array($room, ['COMMON', 'ALL', 'AUX', 'OTHER-COMMON', 'PCP PRIME', 'OLD PCP'], true)) {
            if ($bld === 'STUDIO') {
                return ['floor_number' => 1, 'floor_label' => 'Studio Wing'];
            }
            if ($bld === 'OLD_PCP') {
                return ['floor_number' => 0, 'floor_label' => 'Old PCP Block'];
            }

            return ['floor_number' => 99, 'floor_label' => 'Common Area'];
        }

        if ($bld === 'STUDIO' || str_contains($room, 'STUDIO')) {
            return ['floor_number' => 1, 'floor_label' => 'Studio Wing'];
        }

        if (str_contains($room, '5F') || str_contains($room, '5TH FLOOR')) {
            return ['floor_number' => 5, 'floor_label' => '5th Floor'];
        }

        if (str_contains($room, 'BASEMENT')) {
            return ['floor_number' => -1, 'floor_label' => 'Basement'];
        }

        // Academic Block-04 (PaRC): B4-01..02 Ground, 03..04 1st, 05..06 2nd, 07..08 3rd, 09..10 4th
        if ($bld === 'B4' && preg_match('/(\d{1,2})\s*$/', $room, $m)) {
            $num = (int) $m[1];

            return match (true) {
                $num <= 2 => ['floor_number' => 0, 'floor_label' => 'Ground Floor'],
                $num <= 4 => ['floor_number' => 1, 'floor_label' => '1st Floor'],
                $num <= 6 => ['floor_number' => 2, 'floor_label' => '2nd Floor'],
                $num <= 8 => ['floor_number' => 3, 'floor_label' => '3rd Floor'],
                default => ['floor_number' => 4, 'floor_label' => '4th Floor'],
            };
        }

        // PCP Prime (PaRC): 01..03 1st, 04..06 2nd, 07..11 3rd
        if ($bld === 'PRIME' && preg_match('/(\d{1,2})\s*$/', $room, $m)) {
            $num = (int) $m[1];

            return match (true) {
                $num <= 3 => ['floor_number' => 1, 'floor_label' => '1st Floor'],
                $num <= 6 => ['floor_number' => 2, 'floor_label' => '2nd Floor'],
                default => ['floor_number' => 3, 'floor_label' => '3rd Floor'],
            };
        }

        // Wisdom Tower (PiRC): WT-41..43 Ground, 44..47 1st, 48..51 2nd, 52..55 3rd, 56..58 Basement
        if ($bld === 'WT' && preg_match('/(\d{2})\s*$/', $room, $m)) {
            $num = (int) $m[1];

            return match (true) {
                $num >= 41 && $num <= 43 => ['floor_number' => 0, 'floor_label' => 'Ground Floor'],
                $num >= 44 && $num <= 47 => ['floor_number' => 1, 'floor_label' => '1st Floor'],
                $num >= 48 && $num <= 51 => ['floor_number' => 2, 'floor_label' => '2nd Floor'],
                $num >= 52 && $num <= 55 => ['floor_number' => 3, 'floor_label' => '3rd Floor'],
                $num >= 56 && $num <= 58 => ['floor_number' => -1, 'floor_label' => 'Basement'],
                default => ['floor_number' => 99, 'floor_label' => 'Common Area'],
            };
        }

        // Elanza Heights (PiRC): EZ-21..24 1st, 25..33 2nd, 34..37 3rd, 38..40 4th, EZ-12 1st
        if ($bld === 'EZH' && preg_match('/(\d{2})\s*$/', $room, $m)) {
            $num = (int) $m[1];

            return match (true) {
                $num <= 24 => ['floor_number' => 1, 'floor_label' => '1st Floor'],
                $num <= 33 => ['floor_number' => 2, 'floor_label' => '2nd Floor'],
                $num <= 37 => ['floor_number' => 3, 'floor_label' => '3rd Floor'],
                $num <= 40 => ['floor_number' => 4, 'floor_label' => '4th Floor'],
                default => ['floor_number' => 99, 'floor_label' => 'Common Area'],
            };
        }

        if ($bld === 'OLD_PCP') {
            return ['floor_number' => 0, 'floor_label' => 'Old PCP Block'];
        }

        // Standard 3-digit room numbering (B5-101..408, JPR 101..402, PB-101..)
        if (preg_match('/(\d{3})\s*$/', $room, $m)) {
            $floor = intdiv((int) $m[1], 100);

            return [
                'floor_number' => $floor,
                'floor_label' => self::ordinalFloorLabel($floor),
            ];
        }

        // 1-2 digit room numbers fallback
        if (preg_match('/(\d{1,2})\s*$/', $room, $m)) {
            $num = (int) $m[1];
            if ($num === 0) {
                return ['floor_number' => 0, 'floor_label' => 'Ground Floor'];
            }
        }

        return ['floor_number' => 99, 'floor_label' => 'Common Area'];
    }

    public static function ordinalFloorLabel(int $floor): string
    {
        if ($floor === -1) {
            return 'Basement';
        }
        if ($floor === 0) {
            return 'Ground Floor';
        }
        if ($floor > 0) {
            $mod100 = $floor % 100;
            $suffix = match (true) {
                $mod100 >= 11 && $mod100 <= 13 => 'th',
                $floor % 10 === 1 => 'st',
                $floor % 10 === 2 => 'nd',
                $floor % 10 === 3 => 'rd',
                default => 'th',
            };

            return "{$floor}{$suffix} Floor";
        }

        return "Floor {$floor}";
    }

    /**
     * Generate ordered floor labels for a building configured with N upper floors.
     *
     * @return list<string>
     */
    public static function buildFloorLabels(
        int $totalFloors,
        bool $includeGround = true,
        bool $includeBasement = false,
    ): array {
        $labels = [];
        if ($includeBasement) {
            $labels[] = 'Basement';
        }
        if ($includeGround) {
            $labels[] = 'Ground Floor';
        }
        $capped = max(0, min(30, $totalFloors));
        for ($i = 1; $i <= $capped; $i++) {
            $labels[] = self::ordinalFloorLabel($i);
        }

        return $labels !== [] ? $labels : ['Ground Floor'];
    }

    /**
     * Canonical list of named building floors shown in Admin / Floor filters.
     *
     * @return list<string>
     */
    public static function standardFloorOptions(): array
    {
        return [
            'Basement',
            'Ground Floor',
            '1st Floor',
            '2nd Floor',
            '3rd Floor',
            '4th Floor',
            '5th Floor',
            'Studio Wing',
            'Old PCP Block',
            'Common Area',
        ];
    }

    public static function canonicalFloorLabel(string $label): string
    {
        $trimmed = trim(preg_replace('/\s+/', ' ', $label) ?? '');
        if ($trimmed === '') {
            return '';
        }

        $lower = strtolower($trimmed);
        if (in_array($lower, ['0', 'g', 'gf', 'ground', 'ground floor'], true)) {
            return 'Ground Floor';
        }
        if (in_array($lower, ['-1', 'b', 'basement'], true)) {
            return 'Basement';
        }
        if (preg_match('/^(\d+)(?:st|nd|rd|th)?(?:\s*floor)?$/i', $trimmed, $m)) {
            $num = (int) $m[1];
            if ($num === 0) {
                return 'Ground Floor';
            }
            if ($num > 0 && $num <= 30) {
                return self::ordinalFloorLabel($num);
            }
        }

        return $trimmed;
    }

    public static function floorNumberForLabel(string $label): int
    {
        $norm = strtolower(trim($label));

        return match ($norm) {
            'basement' => -1,
            'ground floor', 'old pcp block' => 0,
            '1st floor', 'studio wing' => 1,
            '2nd floor' => 2,
            '3rd floor' => 3,
            '4th floor' => 4,
            '5th floor' => 5,
            '6th floor' => 6,
            default => preg_match('/^(\d+)/', $norm, $m) ? (int) $m[1] : 99,
        };
    }
}
