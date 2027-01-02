<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Support\SchemaMemo;
use Illuminate\Support\Facades\Schema;

final class RoomType extends Model
{
    protected $fillable = [
        'code',
        'name',
        'description',
        'is_exclusive',
        'is_system',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'is_exclusive' => 'boolean',
            'is_system' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /**
     * Canonical institutional room categories. Super Admin can add or customize additional types anytime.
     *
     * @return list<array{code: string, name: string, description: string, is_exclusive: bool, is_system: bool, sort_order: int}>
     */
    public static function defaultRows(): array
    {
        return [
            [
                'code' => 'CLASSROOM',
                'name' => 'Class',
                'description' => 'Exclusive lecture classroom; blocks double-booking overlaps in the same room.',
                'is_exclusive' => true,
                'is_system' => true,
                'sort_order' => 1,
            ],
            [
                'code' => 'STUDIO',
                'name' => 'Recording',
                'description' => 'Exclusive recording studio; blocks overlapping recording bookings.',
                'is_exclusive' => true,
                'is_system' => true,
                'sort_order' => 2,
            ],
            [
                'code' => 'DOUBT_HALL',
                'name' => 'Doubt Hall (DC)',
                'description' => 'Shared doubt clearing hall; multiple teachers may operate in parallel.',
                'is_exclusive' => false,
                'is_system' => true,
                'sort_order' => 3,
            ],
            [
                'code' => 'SMTP',
                'name' => 'SMTP',
                'description' => 'Study Material / Test Preparation workroom (shared faculty hall).',
                'is_exclusive' => false,
                'is_system' => true,
                'sort_order' => 4,
            ],
            [
                'code' => 'AJC',
                'name' => 'AJC',
                'description' => 'Academic Job Card / Academic Coordination room.',
                'is_exclusive' => false,
                'is_system' => false,
                'sort_order' => 5,
            ],
            [
                'code' => 'TPF',
                'name' => 'TPF',
                'description' => 'Test Paper Factory / Paper preparation room.',
                'is_exclusive' => false,
                'is_system' => false,
                'sort_order' => 6,
            ],
            [
                'code' => 'COMMON',
                'name' => 'Common Hall',
                'description' => 'General shared institutional space (no single-slot room lock).',
                'is_exclusive' => false,
                'is_system' => true,
                'sort_order' => 7,
            ],
        ];
    }

    public static function ensureDefaults(): void
    {
        if (! SchemaMemo::hasTable('room_types')) {
            return;
        }

        if (self::query()->exists()) {
            return;
        }

        $now = now();
        foreach (self::defaultRows() as $row) {
            self::query()->updateOrCreate(
                ['code' => $row['code']],
                [
                    'name' => $row['name'],
                    'description' => $row['description'],
                    'is_exclusive' => $row['is_exclusive'],
                    'is_system' => $row['is_system'],
                    'is_active' => true,
                    'sort_order' => $row['sort_order'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            );
        }
    }

    /**
     * @return list<string>
     */
    public static function exclusiveCodes(): array
    {
        if (! SchemaMemo::hasTable('room_types')) {
            return ['CLASSROOM', 'STUDIO'];
        }

        self::ensureDefaults();

        $codes = self::query()
            ->where('is_active', true)
            ->where('is_exclusive', true)
            ->pluck('code')
            ->map(static fn (string $c): string => strtoupper(trim($c)))
            ->filter()
            ->values()
            ->all();

        return $codes !== [] ? $codes : ['CLASSROOM', 'STUDIO'];
    }

    /**
     * @return list<string>
     */
    public static function activeCodes(): array
    {
        if (! SchemaMemo::hasTable('room_types')) {
            return ['CLASSROOM', 'STUDIO', 'DOUBT_HALL', 'SMTP', 'AJC', 'TPF', 'COMMON'];
        }

        self::ensureDefaults();

        return self::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->pluck('code')
            ->map(static fn (string $c): string => strtoupper(trim($c)))
            ->values()
            ->all();
    }
}
