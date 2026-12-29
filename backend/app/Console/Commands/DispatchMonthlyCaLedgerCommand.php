<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\FacultyPenaltyMonthlyLedger;
use App\Models\OperationalPolicy;
use App\Models\User;
use App\Services\PenaltyLedgerService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

final class DispatchMonthlyCaLedgerCommand extends Command
{
    protected $signature = 'penalties:dispatch-monthly-ca {--month= : Override billing month YYYY-MM} {--force : Ignore day/time schedule check}';

    protected $description = 'Automatically generate and dispatch the prior month CL deduction & carry-forward statement to CA / Accounts.';

    public function handle(PenaltyLedgerService $penaltyService): int
    {
        if (! Schema::hasTable('operational_policies') || ! Schema::hasTable('faculty_penalty_monthly_ledgers')) {
            $this->info('Required tables not ready.');

            return self::SUCCESS;
        }

        $nowIst = now('Asia/Kolkata');
        $policy = OperationalPolicy::forDate($nowIst->toDateString());

        if (! $this->option('force')) {
            if (! (bool) ($policy->auto_send_ca_enabled ?? true)) {
                return self::SUCCESS;
            }
            $dispatchDay = max(1, min(28, (int) ($policy->ca_dispatch_day ?? 1)));
            $dispatchTime = preg_match('/^\d{2}:\d{2}$/', (string) ($policy->ca_dispatch_time ?? '09:00')) === 1
                ? (string) $policy->ca_dispatch_time
                : '09:00';

            if ((int) $nowIst->day !== $dispatchDay || $nowIst->format('H:i') < $dispatchTime) {
                return self::SUCCESS;
            }
        }

        $monthOpt = trim((string) ($this->option('month') ?? ''));
        $billingMonth = preg_match('/^\d{4}-\d{2}$/', $monthOpt) === 1
            ? $monthOpt
            : $nowIst->copy()->subMonth()->format('Y-m');

        $dispatchMarkerKey = "ca_auto_dispatched_{$billingMonth}";
        if (! $this->option('force')) {
            if (Cache::has($dispatchMarkerKey)) {
                return self::SUCCESS;
            }
            $alreadyProcessed = FacultyPenaltyMonthlyLedger::query()
                ->where('billing_month', $billingMonth)
                ->where(function ($q): void {
                    $q->whereNotNull('sent_to_ca_at')
                        ->orWhereIn('ca_status', ['SENT_TO_CA', 'APPROVED', 'RETURNED']);
                })
                ->exists();
            if ($alreadyProcessed) {
                Cache::put($dispatchMarkerKey, true, $nowIst->copy()->addDays(40));

                return self::SUCCESS;
            }
        }

        $actor = User::query()
            ->where('role', UserRole::ADMIN_HEAD->value)
            ->where('is_active', true)
            ->orderBy('id')
            ->first()
            ?? User::query()->where('is_super_admin', true)->where('is_active', true)->orderBy('id')->first();

        if ($actor === null) {
            $this->warn('No active Academic Head / Super Admin user found to attribute monthly CA dispatch.');

            return self::FAILURE;
        }

        $result = $penaltyService->dispatchMonthToCa(
            billingMonth: $billingMonth,
            actor: $actor,
            campusId: null,
            dispatchNotices: true,
            customAhNote: "Automated start-of-month dispatch for {$billingMonth}.",
        );

        if (! $this->option('force')) {
            Cache::put($dispatchMarkerKey, true, $nowIst->copy()->addDays(40));
        }

        $this->info("Dispatched {$result['dispatched_count']} ledger(s) for {$billingMonth} to {$result['ca_users_notified']} CA user(s).");

        return self::SUCCESS;
    }
}
