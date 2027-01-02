<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

final class AdminUserQueryService
{
    /**
     * Build the campus-, wing-, role-, status-, and search-scoped managed users query.
     *
     * @return Builder<User>
     */
    public function buildScopedQuery(User $actor, Request $request): Builder
    {
        $actorWingId = $actor->wingRestrictedCampusId();
        $requestedCampusId = $request->filled('campus_id') && (int) $request->query('campus_id') > 0
            ? (int) $request->query('campus_id')
            : null;
        $campusFilterId = $actorWingId ?? $requestedCampusId;
        $search = strtolower(trim((string) $request->query('search', '')));
        $roleFilter = strtoupper(trim((string) $request->query('role', 'ALL')));
        $statusFilter = strtoupper(trim((string) $request->query('status', 'ALL')));

        $query = User::query()
            ->where('role', '!=', UserRole::PLATFORM_OWNER->value);

        if ($actorWingId !== null) {
            $query->where(function (Builder $ns): void {
                $ns->where('is_super_admin', false)
                    ->orWhereNull('is_super_admin');
            })->where('role', '!=', UserRole::ADMIN_HEAD->value);
        }

        if ($campusFilterId !== null) {
            $this->applyCampusVisibilityFilter($query, $campusFilterId);
        }

        if ($roleFilter !== 'ALL') {
            $query->where('role', $roleFilter);
        }

        if ($statusFilter === 'ACTIVE') {
            $query->where('is_active', true);
        } elseif ($statusFilter === 'INACTIVE') {
            $query->where('is_active', false);
        }

        if ($search !== '') {
            $this->applySearchFilter($query, $search);
        }

        return $query;
    }

    /**
     * Execute SQL-paginated managed user listing (default pagination ON: per_page=50, max=100).
     *
     * @param  Builder<User>  $query
     * @param  callable(User): array<string, mixed>  $serializer
     * @return array{items: list<array<string, mixed>>, meta: array<string, int|bool>}
     */
    public function paginate(Builder $query, Request $request, callable $serializer): array
    {
        $total = (clone $query)->count();

        $orderedQuery = $query
            ->with(['campus', 'assignedBuilding', 'assignedBuildings.campus', 'assignedRooms.building', 'faculty.homeCampus', 'faculty.campusAssignments.campus'])
            ->orderByDesc('is_active')
            ->orderByDesc('is_super_admin')
            ->orderByRaw("CASE role WHEN 'ADMIN_HEAD' THEN 0 WHEN 'ACADEMIC_HEAD' THEN 1 WHEN 'SCHEDULER' THEN 2 WHEN 'QA_MANAGER' THEN 3 WHEN 'BUILDING_INCHARGE' THEN 4 WHEN 'FLOOR_INCHARGE' THEN 5 ELSE 6 END")
            ->orderBy('name');

        // Default pagination protects against unbounded payloads on large directories.
        $perPage = max(1, min(100, (int) $request->query('per_page', 50)));
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min($lastPage, max(1, (int) $request->query('page', 1)));
        $offset = ($page - 1) * $perPage;

        $items = $orderedQuery->offset($offset)->limit($perPage)->get()
            ->map($serializer)
            ->values()
            ->all();

        return [
            'items' => $items,
            'meta' => [
                'current_page' => $page,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $total,
                'paginated' => true,
            ],
        ];
    }

    /**
     * @param  Builder<User>  $query
     */
    private function applyCampusVisibilityFilter(Builder $query, int $campusFilterId): void
    {
        $query->where(function (Builder $campusQ) use ($campusFilterId): void {
            $campusQ->where(function (Builder $superQ) use ($campusFilterId): void {
                $superQ->where(function (Builder $sa): void {
                    $sa->where('is_super_admin', true)
                        ->orWhere('role', UserRole::ADMIN_HEAD->value);
                })->where('campus_id', $campusFilterId);
            })->orWhere(function (Builder $nonSuperQ) use ($campusFilterId): void {
                $nonSuperQ->where(function (Builder $ns): void {
                    $ns->where('is_super_admin', false)
                        ->orWhereNull('is_super_admin');
                })->where('role', '!=', UserRole::ADMIN_HEAD->value)
                    ->where(function (Builder $visQ) use ($campusFilterId): void {
                        $visQ->whereHas('faculty', function (Builder $fq) use ($campusFilterId): void {
                            $fq->whereRaw("UPPER(COALESCE(visibility_mode, 'WING_SCOPED')) = 'GLOBAL'")
                                ->orWhereHas('campusAssignments', fn (Builder $ca) => $ca->where('campus_id', $campusFilterId))
                                ->orWhere(function (Builder $homeQ) use ($campusFilterId): void {
                                    $homeQ->doesntHave('campusAssignments')
                                        ->where('home_campus_id', $campusFilterId);
                                });
                        })->orWhere(function (Builder $noFacQ) use ($campusFilterId): void {
                            $noFacQ->doesntHave('faculty')
                                ->where(function (Builder $uVisQ) use ($campusFilterId): void {
                                    $uVisQ->whereRaw("UPPER(COALESCE(visibility_mode, 'WING_SCOPED')) = 'GLOBAL'")
                                        ->orWhereJsonContains('visible_campus_ids', $campusFilterId)
                                        ->orWhere(function (Builder $fallbackQ) use ($campusFilterId): void {
                                            $fallbackQ->where(function (Builder $emptyQ): void {
                                                $emptyQ->whereNull('visible_campus_ids')
                                                    ->orWhereJsonLength('visible_campus_ids', 0);
                                            })->where('campus_id', $campusFilterId);
                                        });
                                });
                        });
                    });
            });
        });
    }

    /**
     * @param  Builder<User>  $query
     */
    private function applySearchFilter(Builder $query, string $search): void
    {
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search);
        $like = "%{$escaped}%";
        $query->where(function (Builder $sq) use ($like): void {
            $sq->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("LOWER(email) LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("LOWER(COALESCE(phone, '')) LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("LOWER(COALESCE(employee_code, '')) LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("LOWER(COALESCE(department, '')) LIKE ? ESCAPE '!'", [$like])
                ->orWhereHas('faculty', function (Builder $fq) use ($like): void {
                    $fq->whereRaw("LOWER(COALESCE(faculty_code, '')) LIKE ? ESCAPE '!'", [$like])
                        ->orWhereRaw("LOWER(COALESCE(emp_code, '')) LIKE ? ESCAPE '!'", [$like]);
                })
                ->orWhereHas('campus', function (Builder $cq) use ($like): void {
                    $cq->whereRaw("LOWER(COALESCE(code, '')) LIKE ? ESCAPE '!'", [$like]);
                });
        });
    }
}
