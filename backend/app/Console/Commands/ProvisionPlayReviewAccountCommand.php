<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\PublicationStage;
use App\Enums\ScheduleStatus;
use App\Enums\TaskType;
use App\Enums\UserRole;
use App\Models\Building;
use App\Models\Campus;
use App\Models\Faculty;
use App\Models\FacultyCampusAssignment;
use App\Models\FacultyDprTask;
use App\Models\User;
use App\Support\PermissionCatalog;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class ProvisionPlayReviewAccountCommand extends Command
{
    private const DEMO_FACULTY_CODE = 'PLAYREV';

    private const DEMO_SOURCE = 'PLAY_REVIEW_DEMO';

    protected $signature = 'pcp:provision-play-review-account
                            {--phone= : 10-digit mobile number (defaults to PLAY_REVIEW_DEMO_PHONE config or 9000000099)}
                            {--email=play.reviewer@coachingsinsikar.com : Email address for the demo TEACHER account}
                            {--name=Play Store Reviewer : Display name for the demo TEACHER account}
                            {--password= : Explicit password (min policy length; only applied when creating or with --rotate-password)}
                            {--date= : Starting schedule date YYYY-MM-DD in Asia/Kolkata (defaults to today)}
                            {--days=7 : Number of consecutive days to seed sample published DPR tasks (1-30)}
                            {--rotate-password : Reset password and revoke existing sessions/passkeys}
                            {--deactivate : Safely deactivate the demo reviewer account and revoke its sessions/passkeys}
                            {--force : Required in production environment}';

    protected $description = 'Safely provision/refresh an isolated non-2FA TEACHER demo account and sample published DPR tasks for Google Play / App Store review.';

    public function handle(): int
    {
        if (app()->environment('production') && ! $this->option('force')) {
            $this->error('Refusing to run in production without --force.');

            return self::FAILURE;
        }

        if ($this->option('deactivate')) {
            $demoFaculty = Faculty::query()->with('user')->where('faculty_code', self::DEMO_FACULTY_CODE)->first();
            if ($demoFaculty?->user === null) {
                $this->warn('No Play Store reviewer demo account found to deactivate.');

                return self::SUCCESS;
            }
            if ($demoFaculty->user->role !== UserRole::TEACHER || $demoFaculty->user->isSuperAdmin() || $demoFaculty->user->isSupportOwner()) {
                $this->error('Refusing to deactivate a non-TEACHER or privileged account.');

                return self::FAILURE;
            }
            $demoFaculty->user->forceFill([
                'is_active' => false,
                'remember_token' => Str::random(60),
            ])->save();
            $demoFaculty->user->tokens()->delete();
            \App\Models\UserPasskey::revokeAllForUser($demoFaculty->user->id, 'ACCOUNT_DEACTIVATED');
            if (config('session.driver') === 'database' && Schema::hasTable('sessions')) {
                DB::table('sessions')->where('user_id', $demoFaculty->user->id)->delete();
            }
            $this->info('Play Store reviewer demo account deactivated and sessions/passkeys revoked.');

            return self::SUCCESS;
        }

        $rawPhone = trim((string) ($this->option('phone') ?: config('services.play_review.phone', '9000000099')));
        $phoneDigits = preg_replace('/\D+/', '', $rawPhone) ?? '';
        $phone = strlen($phoneDigits) >= 10 ? substr($phoneDigits, -10) : $phoneDigits;
        if (strlen($phone) !== 10) {
            $this->error('Phone number must be exactly 10 digits (e.g. --phone=9000000099).');

            return self::FAILURE;
        }

        $email = strtolower(trim((string) $this->option('email')));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->error('Please provide a valid email address via --email.');

            return self::FAILURE;
        }

        $name = trim((string) $this->option('name'));
        if ($name === '') {
            $name = 'Play Store Reviewer';
        }

        $minPasswordLen = max(8, (int) config('auth.min_password_length', 12));
        $cliPassword = trim((string) $this->option('password'));
        $configPassword = trim((string) config('services.play_review.password', ''));
        $explicitPassword = $cliPassword !== '' ? $cliPassword : $configPassword;
        if ($explicitPassword !== '' && strlen($explicitPassword) < $minPasswordLen) {
            $this->error("Demo account password must be at least {$minPasswordLen} characters long.");

            return self::FAILURE;
        }

        $days = max(1, min(30, (int) $this->option('days')));
        $rawDate = trim((string) $this->option('date'));
        try {
            if ($rawDate !== '') {
                $parsed = Carbon::createFromFormat('Y-m-d', $rawDate, 'Asia/Kolkata');
                if ($parsed === false || $parsed->toDateString() !== $rawDate) {
                    $this->error('Invalid --date calendar value. Use a real YYYY-MM-DD date.');

                    return self::FAILURE;
                }
                $startDate = $parsed->startOfDay();
            } else {
                $startDate = Carbon::now('Asia/Kolkata')->startOfDay();
            }
        } catch (\Throwable) {
            $this->error('Invalid --date format. Use YYYY-MM-DD.');

            return self::FAILURE;
        }

        $existingDemoFaculty = Faculty::query()
            ->with('user')
            ->where('faculty_code', self::DEMO_FACULTY_CODE)
            ->first();

        $existingDemoUser = $existingDemoFaculty?->user;

        // Safety guard: never modify or collide with real staff / admin accounts (including formatted +91/0 phones).
        $existingEmailConflict = User::query()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->when($existingDemoUser !== null, fn ($q) => $q->where('id', '!=', $existingDemoUser->id))
            ->exists();
        $existingPhoneConflict = User::query()
            ->when($existingDemoUser !== null, fn ($q) => $q->where('id', '!=', $existingDemoUser->id))
            ->whereNotNull('phone')
            ->get(['id', 'phone'])
            ->contains(static function (User $u) use ($phone): bool {
                $digits = preg_replace('/\D+/', '', (string) $u->phone) ?? '';
                $last10 = strlen($digits) >= 10 ? substr($digits, -10) : $digits;

                return $last10 === $phone;
            });

        if ($existingEmailConflict || $existingPhoneConflict) {
            $this->error('Refusing to overwrite an existing non-demo account matching that phone or email. Choose a unique --phone / --email.');

            return self::FAILURE;
        }

        if ($existingDemoUser !== null && ($existingDemoUser->isSuperAdmin() || $existingDemoUser->isSupportOwner() || $existingDemoUser->role !== UserRole::TEACHER)) {
            $this->error('Refusing to alter a non-TEACHER or privileged account.');

            return self::FAILURE;
        }

        $campusQuery = Campus::query()->orderBy('id');
        if (Schema::hasColumn('campuses', 'is_active')) {
            $campus = (clone $campusQuery)->where('is_active', true)->first() ?? $campusQuery->first();
        } else {
            $campus = $campusQuery->first();
        }

        $building = null;
        if ($campus !== null) {
            $buildingQuery = Building::query()->where('campus_id', $campus->id)->orderBy('id');
            if (Schema::hasColumn('buildings', 'is_active')) {
                $building = (clone $buildingQuery)->where('is_active', true)->first() ?? $buildingQuery->first();
            } else {
                $building = $buildingQuery->first();
            }
        }

        $rotatePassword = (bool) $this->option('rotate-password');
        $passwordToDisplay = null;

        /** @var array{user: User, faculty: Faculty, tasks_created: int, created_user: bool} $result */
        $result = DB::transaction(function () use (
            $existingDemoUser,
            $existingDemoFaculty,
            $phone,
            $email,
            $name,
            $cliPassword,
            $explicitPassword,
            $rotatePassword,
            $campus,
            $building,
            $startDate,
            $days,
            &$passwordToDisplay
        ): array {
            $createdUser = false;
            $passwordChanged = false;
            $user = $existingDemoUser;

            if ($user === null) {
                $createdUser = true;
                $plainPassword = $explicitPassword !== '' ? $explicitPassword : Str::password(16, symbols: false);
                $passwordToDisplay = $plainPassword;
                $user = new User();
                $user->password = $plainPassword;
            } elseif ($rotatePassword || $cliPassword !== '') {
                $plainPassword = $explicitPassword !== '' ? $explicitPassword : Str::password(16, symbols: false);
                $passwordToDisplay = $plainPassword;
                $user->password = $plainPassword;
                $passwordChanged = true;
            }

            $user->name = $name;
            $user->email = $email;
            $user->phone = $phone;
            $user->role = UserRole::TEACHER;
            $user->campus_id = $campus?->id;
            $user->is_active = true;
            $user->is_super_admin = false;
            $user->visibility_mode = 'WING_SCOPED';
            $user->permissions = PermissionCatalog::defaultsForRole(UserRole::TEACHER, false);
            $user->must_change_password = false;

            if (Schema::hasColumn('users', 'two_factor_otp_enabled')) {
                $user->two_factor_otp_enabled = false;
            }
            if (Schema::hasColumn('users', 'failed_login_attempts')) {
                $user->failed_login_attempts = 0;
            }
            if (Schema::hasColumn('users', 'locked_until')) {
                $user->locked_until = null;
            }
            $user->save();
            if ($passwordChanged) {
                $user->forceFill(['remember_token' => Str::random(60)])->save();
                $user->tokens()->delete();
                \App\Models\UserPasskey::revokeAllForUser($user->id, 'PASSWORD_CHANGED');
                if (config('session.driver') === 'database' && Schema::hasTable('sessions')) {
                    DB::table('sessions')->where('user_id', $user->id)->delete();
                }
            }

            $faculty = $existingDemoFaculty ?? new Faculty();
            $faculty->user_id = $user->id;
            $faculty->faculty_code = self::DEMO_FACULTY_CODE;
            $faculty->name = $name;
            $faculty->subject = 'Physics';
            $faculty->phone = $phone;
            $faculty->email = $email;
            $faculty->home_campus_id = $campus?->id;
            $faculty->visibility_mode = 'WING_SCOPED';
            $faculty->designation = 'FACULTY';
            $faculty->default_shift_start = '09:00:00';
            $faculty->default_shift_end = '13:00:00';
            $faculty->min_daily_duty_minutes = 180;
            // Exclude reviewer demo account from real low-duty audits & floor monitoring alerts.
            $faculty->monitoring_enabled = false;
            $faculty->include_in_low_duty_audit = false;
            $faculty->is_hod_excluded = true;
            $faculty->save();

            $tasksCreated = 0;
            if ($campus !== null) {
                FacultyCampusAssignment::query()->firstOrCreate(
                    [
                        'faculty_id' => $faculty->id,
                        'campus_id' => $campus->id,
                        'division' => 'ALL',
                    ],
                    [
                        'is_primary' => true,
                        'shift_opening' => '09:00:00',
                        'shift_closing' => '13:00:00',
                        'source_status' => 'PRESENT',
                    ]
                );

                $templates = [
                    [
                        'task_type' => TaskType::OFFLINE_CLASS->value,
                        'start_time' => '09:00:00',
                        'end_time' => '10:30:00',
                        'duration_minutes' => 90,
                        'batch_display' => 'DEMO-JEE-A1',
                        'short_class_label' => 'DEMO-1',
                        'raw_task_label' => 'Demo Physics Lecture (Play Store Review)',
                    ],
                    [
                        'task_type' => TaskType::DOUBT_CLEARING->value,
                        'start_time' => '11:00:00',
                        'end_time' => '12:30:00',
                        'duration_minutes' => 90,
                        'batch_display' => 'DEMO-DOUBT-A1',
                        'short_class_label' => 'DEMO-DC',
                        'raw_task_label' => 'Demo Doubt Clearing Session (Play Store Review)',
                    ],
                ];

                for ($offset = 0; $offset < $days; $offset++) {
                    $dateStr = $startDate->copy()->addDays($offset)->toDateString();

                    foreach ($templates as $tpl) {
                        $exists = FacultyDprTask::query()
                            ->where('faculty_id', $faculty->id)
                            ->whereDate('schedule_date', $dateStr)
                            ->where('start_time', $tpl['start_time'])
                            ->where('source', self::DEMO_SOURCE)
                            ->exists();

                        if ($exists) {
                            continue;
                        }

                        // Leave room_id null so reviewer demo slots never clash with real rooms/floor queues.
                        FacultyDprTask::query()->create([
                            'ocs_slot_id' => null,
                            'schedule_date' => $dateStr,
                            'faculty_id' => $faculty->id,
                            'campus_id' => $campus->id,
                            'credit_campus_id' => $campus->id,
                            'building_id' => $building?->id,
                            'room_id' => null,
                            'batch_display' => $tpl['batch_display'],
                            'short_class_label' => $tpl['short_class_label'],
                            'subject' => 'Physics',
                            'task_type' => $tpl['task_type'],
                            'start_time' => $tpl['start_time'],
                            'end_time' => $tpl['end_time'],
                            'duration_minutes' => $tpl['duration_minutes'],
                            'day_rule' => 'DAILY',
                            'status' => ScheduleStatus::PUBLISHED->value,
                            'published_at' => now(),
                            'publication_stage' => PublicationStage::FINAL_10PM->value,
                            'source' => self::DEMO_SOURCE,
                            'raw_task_label' => $tpl['raw_task_label'],
                        ]);
                        $tasksCreated++;
                    }
                }
            }

            return [
                'user' => $user,
                'faculty' => $faculty,
                'tasks_created' => $tasksCreated,
                'created_user' => $createdUser,
            ];
        });

        $this->info($result['created_user']
            ? 'Play Store reviewer TEACHER demo account created.'
            : 'Play Store reviewer TEACHER demo account refreshed.');

        if ($campus === null) {
            $this->warn('No campus record found — skipped sample DPR tasks. Create a campus first and re-run this command.');
        } else {
            $this->info("Sample published DPR tasks created: {$result['tasks_created']} (covering {$days} day(s) from {$startDate->toDateString()}).");
        }

        $this->line('');
        $this->line('=== Google Play Console -> App content -> Sign in details ===');
        $this->line("Name:            {$name} (TEACHER, 2FA OTP disabled)");
        $this->line("Username/Mobile: {$phone}");
        $this->line("Email (alt):     {$email}");
        $this->line('Faculty Code:    '.self::DEMO_FACULTY_CODE);
        if ($passwordToDisplay !== null) {
            $this->line("Password:        {$passwordToDisplay}");
            $this->warn('Store this password safely and enter it directly in Play Console (it will not be shown again unless you pass --rotate-password).');
        } else {
            $this->line('Password:        (unchanged — pass --rotate-password to generate a new one)');
        }
        $this->line('Instructions:    Sign in with the 10-digit mobile number and password above. Public registration is disabled; this is a dedicated non-admin TEACHER demo account with no 2FA OTP.');

        return self::SUCCESS;
    }
}
