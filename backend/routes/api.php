<?php

declare(strict_types=1);

use App\Http\Controllers\Api\AcademicCalendarController;
use App\Http\Controllers\Api\AdminActionOtpController;
use App\Http\Controllers\Api\AdminUserController;
use App\Http\Controllers\Api\AnalyticsController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BatchController;
use App\Http\Controllers\Api\CaAccountsController;
use App\Http\Controllers\Api\FacultyDprController;
use App\Http\Controllers\Api\FloorMonitoringController;
use App\Http\Controllers\Api\GovernanceController;
use App\Http\Controllers\Api\InfrastructureController;
use App\Http\Controllers\Api\LiveClassesController;
use App\Http\Controllers\Api\MetaController;
use App\Http\Controllers\Api\OcsMatrixController;
use App\Http\Controllers\Api\PasskeyController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\PushBroadcastController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\ResolutionAndNoticeController;
use App\Http\Controllers\Api\RoomBreakSlotController;
use App\Http\Controllers\Api\SettingsAndGovernanceController;
use App\Http\Controllers\Api\StaffNoticeController;
use App\Http\Controllers\Api\StaffPenaltyController;
use App\Http\Controllers\Api\TeacherPortalController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('/health', fn () => response()->json(['success' => true, 'service' => 'pcp-academic-ops-api']));

    Route::get('/auth/client-config', [AuthController::class, 'clientConfig']);
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::post('/auth/login/verify-otp', [AuthController::class, 'verifyTwoFactorLoginOtp'])->middleware('throttle:otp');
    Route::post('/auth/login-otp/send', [AuthController::class, 'sendLoginOtp'])->middleware('throttle:otp');
    Route::post('/auth/login-otp/verify', [AuthController::class, 'verifyLoginOtp'])->middleware('throttle:otp');
    Route::post('/auth/forgot-password/send-email-otp', [AuthController::class, 'sendEmailResetOtp'])->middleware('throttle:otp');
    Route::post('/auth/forgot-password/verify-email-reset', [AuthController::class, 'verifyEmailResetOtp'])->middleware('throttle:otp');
    Route::post('/auth/forgot-password/phone-lookup', [AuthController::class, 'phoneLookup'])->middleware('throttle:phone-lookup');
    Route::post('/auth/forgot-password/firebase-phone-reset', [AuthController::class, 'resetPasswordWithFirebasePhone'])->middleware('throttle:otp');
    Route::post('/auth/passkeys/login/options', [PasskeyController::class, 'loginOptions'])->middleware('throttle:passkey-login');
    Route::post('/auth/passkeys/login/verify', [PasskeyController::class, 'loginVerify'])->middleware('throttle:passkey-login');

    Route::post('/auth/logout', [AuthController::class, 'logout'])->middleware('auth:sanctum');

    Route::middleware(['auth:sanctum', 'active', 'throttle:api'])->group(function (): void {
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::post('/auth/change-password', [AuthController::class, 'changePassword'])->middleware('throttle:password-verify');
        Route::get('/auth/passkeys', [PasskeyController::class, 'index']);
        Route::post('/auth/passkeys/register/options', [PasskeyController::class, 'registerOptions']);
        Route::post('/auth/passkeys/register/verify', [PasskeyController::class, 'registerVerify']);
        Route::delete('/auth/passkeys/{passkey}', [PasskeyController::class, 'destroy']);
        Route::post('/push-subscriptions', [AuthController::class, 'subscribePush']);
        Route::delete('/push-subscriptions', [AuthController::class, 'unsubscribePush']);
        Route::post('/push-subscriptions/test', [AuthController::class, 'testPush']);

        Route::get('/meta/bootstrap', [MetaController::class, 'bootstrap']);
        Route::get('/meta/policies', [SettingsAndGovernanceController::class, 'showSettings']);
        Route::get('/notifications', [AnalyticsController::class, 'notifications']);
        Route::post('/notifications/seen', [AnalyticsController::class, 'markNotificationsSeen']);
        Route::post('/notifications/dismiss', [AnalyticsController::class, 'dismissNotifications']);

        // Personal Bio-Data Profile & Self Leave Requests (Own data for all users; directory & peer edit strictly gated by permission)
        Route::get('/profile', [ProfileController::class, 'me']);
        Route::put('/profile', [ProfileController::class, 'updateMe']);
        Route::post('/profile/avatar', [ProfileController::class, 'uploadAvatar']);
        Route::delete('/profile/avatar', [ProfileController::class, 'removeAvatar']);
        Route::get('/profile/deletion-request', [ProfileController::class, 'myDeletionRequest']);
        Route::post('/profile/deletion-request', [ProfileController::class, 'storeDeletionRequest']);
        Route::get('/my-leaves', [GovernanceController::class, 'myLeaves']);
        Route::post('/my-leaves', [GovernanceController::class, 'storeMyLeave']);
        Route::get('/profiles', [ProfileController::class, 'directory'])
            ->middleware('perm:profile_directory,building_incharge');
        Route::get('/profiles/{kind}/{id}', [ProfileController::class, 'show'])
            ->whereIn('kind', ['user', 'faculty']);
        Route::put('/profiles/{kind}/{id}', [ProfileController::class, 'updateTarget'])
            ->whereIn('kind', ['user', 'faculty'])
            ->middleware('perm:profile_directory,user_access_management');

        // Visual + Tabular Reports & Exports (Daily / Weekly / Monthly / Custom; strict role isolation inside service)
        Route::get('/reports/overview', [ReportController::class, 'overview'])
            ->middleware('perm:reports_self,reports_all_faculty,floor_manager,building_incharge');
        Route::get('/reports/export-csv', [ReportController::class, 'exportCsv'])
            ->middleware('perm:reports_self,reports_all_faculty,floor_manager,building_incharge');
        Route::get('/reports/master-pdf', [ReportController::class, 'masterPdf'])
            ->middleware('perm:reports_all_faculty');
        Route::get('/reports/floor-building', [ReportController::class, 'floorBuildingOversight'])
            ->middleware('perm:building_incharge,floor_manager,reports_all_faculty,audit_alerts');
        Route::get('/reports/floor-building-pdf', [ReportController::class, 'floorBuildingPdf'])
            ->middleware('perm:building_incharge,floor_manager,reports_all_faculty,audit_alerts');
        Route::get('/reports/floor-building-csv', [ReportController::class, 'floorBuildingCsv'])
            ->middleware('perm:building_incharge,floor_manager,reports_all_faculty,audit_alerts');

        // Wing-Wise Live Classes Board (Running Batches per Room Right Now)
        Route::get('/ocs/live-classes', [LiveClassesController::class, 'index'])
            ->middleware('perm:ocs_scheduler,floor_manager,building_incharge,faculty_dpr,reports_all_faculty');

        // Post-Start / Mid-Lecture Teacher Shift & Overlap Displacement Workflow
        // Viewing shifts is allowed for ops roles; executing/previewing/reversing is strictly Academic Head / Admin Head / Super Admin.
        Route::prefix('shifts')->group(function (): void {
            Route::get('/', [\App\Http\Controllers\Api\MidLectureShiftController::class, 'index'])
                ->middleware('perm:ocs_scheduler,floor_manager,building_incharge,faculty_dpr,reports_all_faculty');
            Route::get('/available-teachers', [\App\Http\Controllers\Api\MidLectureShiftController::class, 'availableTeachers'])
                ->middleware('role:ADMIN_HEAD,ACADEMIC_HEAD');
            Route::post('/preview', [\App\Http\Controllers\Api\MidLectureShiftController::class, 'preview'])
                ->middleware('role:ADMIN_HEAD,ACADEMIC_HEAD');
            Route::post('/execute', [\App\Http\Controllers\Api\MidLectureShiftController::class, 'execute'])
                ->middleware('role:ADMIN_HEAD,ACADEMIC_HEAD');
            Route::post('/{shiftEvent}/reverse', [\App\Http\Controllers\Api\MidLectureShiftController::class, 'reverse'])
                ->middleware('role:ADMIN_HEAD,ACADEMIC_HEAD');
            Route::post('/tasks/{task}/segment-eod', [\App\Http\Controllers\Api\MidLectureShiftController::class, 'submitSegmentEod'])
                ->middleware('perm:teacher_portal,ocs_scheduler,faculty_dpr');
        });

        // OCS Timetable Scheduler
        Route::middleware('perm:ocs_scheduler,reports_all_faculty,audit_alerts')->group(function (): void {
            Route::get('/ocs/master-pdf', [OcsMatrixController::class, 'masterPdf']);
            Route::get('/ocs/export-excel', [OcsMatrixController::class, 'exportExcel']);
        });

        Route::middleware('perm:ocs_scheduler')->group(function (): void {
            Route::get('/ocs/matrix', [OcsMatrixController::class, 'matrix']);
            Route::get('/ocs/text-set', [OcsMatrixController::class, 'textSet']);
            Route::post('/ocs/clone-set', [OcsMatrixController::class, 'cloneSet']);
            Route::post('/ocs/clone-week', [OcsMatrixController::class, 'cloneWeek']);
            Route::post('/ocs/apply-text-set', [OcsMatrixController::class, 'applyTextSet']);
            Route::post('/ocs/slots/bulk-dates', [OcsMatrixController::class, 'storeBulkDates']);
            Route::post('/ocs/slots', [OcsMatrixController::class, 'store']);
            Route::put('/ocs/slots/{ocsSlot}', [OcsMatrixController::class, 'update']);
            Route::post('/ocs/slots/{ocsSlot}/assign-substitute', [OcsMatrixController::class, 'assignSubstitute']);
            Route::delete('/ocs/slots/{ocsSlot}', [OcsMatrixController::class, 'destroy']);
            Route::post('/ocs/publish', [OcsMatrixController::class, 'publish']);
        });

        Route::post('/ocs/slots/check-clash', [OcsMatrixController::class, 'checkClash'])
            ->middleware('perm:ocs_scheduler,faculty_dpr');
        Route::get('/ocs/slots/{ocsSlot}', [OcsMatrixController::class, 'show'])
            ->whereNumber('ocsSlot')
            ->middleware('perm:ocs_scheduler,faculty_dpr');
        Route::get('/dpr-tasks/{task}', [FacultyDprController::class, 'showTask'])
            ->whereNumber('task')
            ->middleware('perm:ocs_scheduler,faculty_dpr');

        // Per-Wing Time Slots & Lunch Config (Wing Admin for own wing, Super Admin for any wing)
        Route::get('/ocs/wing-config', [SettingsAndGovernanceController::class, 'wingConfig'])
            ->middleware('perm:ocs_scheduler,user_access_management,faculty_dpr');
        Route::middleware('perm:ocs_scheduler,user_access_management')->prefix('ocs')->group(function (): void {
            Route::post('/wing-time-slots', [SettingsAndGovernanceController::class, 'storeWingTimeSlot']);
            Route::put('/wing-time-slots/{wingTimeSlot}', [SettingsAndGovernanceController::class, 'updateWingTimeSlot']);
            Route::post('/wing-time-slots/{wingTimeSlot}/replace', [SettingsAndGovernanceController::class, 'replaceWingTimeSlot']);
            Route::delete('/wing-time-slots/{wingTimeSlot}', [SettingsAndGovernanceController::class, 'destroyWingTimeSlot']);
            Route::put('/wing-lunch', [SettingsAndGovernanceController::class, 'updateWingLunch']);
            Route::post('/room-breaks', [RoomBreakSlotController::class, 'store']);
            Route::put('/room-breaks/{roomBreakSlot}', [RoomBreakSlotController::class, 'update']);
            Route::delete('/room-breaks/{roomBreakSlot}', [RoomBreakSlotController::class, 'destroy']);
        });
        Route::get('/ocs/room-breaks', [RoomBreakSlotController::class, 'index'])
            ->middleware('perm:ocs_scheduler,user_access_management,reports_all_faculty,floor_manager,building_incharge');

        // Campus Infrastructure & Batch Setup (Head / Super Admin only)
        Route::middleware('perm:user_access_management')->prefix('ocs')->group(function (): void {
            Route::get('/setup-lookups', [InfrastructureController::class, 'setupLookups']);
            Route::get('/campuses', [InfrastructureController::class, 'campusesIndex']);
            Route::post('/campuses', [InfrastructureController::class, 'storeCampus']);
            Route::put('/campuses/{campus}', [InfrastructureController::class, 'updateCampus']);
            Route::delete('/campuses/{campus}', [InfrastructureController::class, 'destroyCampus']);

            Route::get('/divisions', [InfrastructureController::class, 'divisionsIndex']);
            Route::post('/divisions', [InfrastructureController::class, 'storeDivision']);
            Route::put('/divisions/{ocsDivision}', [InfrastructureController::class, 'updateDivision']);
            Route::delete('/divisions/{ocsDivision}', [InfrastructureController::class, 'destroyDivision']);

            Route::get('/batches', [BatchController::class, 'index']);
            Route::post('/batches', [BatchController::class, 'store']);
            Route::put('/batches/{batch}', [BatchController::class, 'update']);
            Route::delete('/batches/{batch}', [BatchController::class, 'destroy']);

            Route::get('/buildings', [InfrastructureController::class, 'buildingsIndex']);
            Route::post('/buildings', [InfrastructureController::class, 'storeBuilding']);
            Route::put('/buildings/{building}', [InfrastructureController::class, 'updateBuilding']);
            Route::delete('/buildings/{building}', [InfrastructureController::class, 'destroyBuilding']);

            Route::get('/rooms', [InfrastructureController::class, 'roomsIndex']);
            Route::post('/rooms', [InfrastructureController::class, 'storeRoom']);
            Route::put('/rooms/{room}', [InfrastructureController::class, 'updateRoom']);
            Route::delete('/rooms/{room}', [InfrastructureController::class, 'destroyRoom']);

            Route::get('/room-types', [InfrastructureController::class, 'roomTypesIndex']);
            Route::post('/room-types', [InfrastructureController::class, 'storeRoomType']);
            Route::put('/room-types/{roomType}', [InfrastructureController::class, 'updateRoomType']);
            Route::delete('/room-types/{roomType}', [InfrastructureController::class, 'destroyRoomType']);

            Route::get('/task-types', [InfrastructureController::class, 'taskTypesIndex']);
            Route::post('/task-types', [InfrastructureController::class, 'storeTaskType']);
            Route::put('/task-types/{taskTypeOption}', [InfrastructureController::class, 'updateTaskType']);
            Route::delete('/task-types/{taskTypeOption}', [InfrastructureController::class, 'destroyTaskType']);
        });

        // Faculty DPR Directory & Duty Management
        Route::get('/faculty/{faculty}/dpr', [FacultyDprController::class, 'show'])
            ->middleware('perm:faculty_dpr,ocs_scheduler,reports_all_faculty,teacher_portal');
        Route::get('/faculty/{faculty}/upcoming-schedule', [FacultyDprController::class, 'upcomingSchedule'])
            ->middleware('perm:faculty_dpr,ocs_scheduler,reports_all_faculty');
        Route::get('/dsp-plans/{plan}/lectures', [OcsMatrixController::class, 'dspPlanLectures'])
            ->middleware('perm:faculty_dpr,ocs_scheduler,reports_all_faculty');
        Route::put('/faculty/{faculty}/visibility', [AdminUserController::class, 'updateFacultyVisibility'])
            ->middleware('perm:user_access_management,profile_directory,ocs_scheduler,faculty_dpr');
        Route::middleware('perm:faculty_dpr,ocs_scheduler')->group(function (): void {
            Route::post('/faculty/{faculty}/dpr-tasks/bulk-dates', [FacultyDprController::class, 'storeBulkTasks']);
            Route::post('/faculty/{faculty}/dpr-tasks', [FacultyDprController::class, 'storeTask']);
            Route::post('/faculty/{faculty}/notify-schedule', [FacultyDprController::class, 'notifySchedule']);
            Route::put('/dpr-tasks/{task}', [FacultyDprController::class, 'updateTask']);
            Route::post('/dpr-tasks/{task}/assign-substitute', [FacultyDprController::class, 'assignSubstitute']);
            Route::delete('/dpr-tasks/{task}', [FacultyDprController::class, 'destroyTask']);
        });
        Route::get('/faculty/{faculty}/report-pdf', [ResolutionAndNoticeController::class, 'facultyReportPdf'])
            ->middleware('perm:reports_all_faculty,notices_dispatch,resolutions_approval,faculty_dpr,ocs_scheduler');

        // Executive Audit, Clashes & Legacy Imports
        Route::middleware('perm:audit_alerts')->group(function (): void {
            Route::get('/analytics/daily', [AnalyticsController::class, 'daily']);
            Route::get('/exports/daily-excel', [AnalyticsController::class, 'exportDailyExcel']);
            Route::get('/imports', [AnalyticsController::class, 'imports']);
            Route::post('/imports/legacy-excel', [AnalyticsController::class, 'uploadLegacyWorkbook']);
        });

        // Admin Resolutions Approval Center
        Route::middleware('perm:resolutions_approval')->group(function (): void {
            Route::get('/admin/resolutions', [ResolutionAndNoticeController::class, 'indexResolutions']);
            Route::post('/admin/resolutions/{objection}/resolve', [ResolutionAndNoticeController::class, 'resolve']);
            Route::post('/admin/notices/{notice}/review-reply', [ResolutionAndNoticeController::class, 'reviewNoticeReply']);
            Route::post('/admin/staff-notices/{staffNotice}/review-reply', [StaffNoticeController::class, 'reviewReply']);
        });

        Route::get('/admin/notices', [ResolutionAndNoticeController::class, 'indexNotices'])
            ->middleware('perm:notices_dispatch,resolutions_approval');
        Route::get('/admin/staff-notices', [StaffNoticeController::class, 'adminIndex'])
            ->middleware('perm:notices_dispatch,resolutions_approval');

        // Admin Formal Notices, Reusable Templates & Complaints Dispatch Center
        Route::middleware('perm:notices_dispatch')->group(function (): void {
            Route::get('/admin/notices/next-reference', [ResolutionAndNoticeController::class, 'nextNoticeReference']);
            Route::post('/admin/notices', [ResolutionAndNoticeController::class, 'storeNotice']);
            Route::post('/admin/notices/preview-pdf', [ResolutionAndNoticeController::class, 'previewFormalNoticePdf']);
            Route::get('/admin/staff-notice-recipients', [StaffNoticeController::class, 'recipients']);
            Route::get('/admin/staff-notices/next-reference', [StaffNoticeController::class, 'nextReference']);
            Route::post('/admin/staff-notices/preview-pdf', [StaffNoticeController::class, 'previewPdf']);
            Route::post('/admin/staff-notices', [StaffNoticeController::class, 'store']);
            Route::get('/admin/notice-templates', [ResolutionAndNoticeController::class, 'indexTemplates']);
            Route::post('/admin/notice-templates', [ResolutionAndNoticeController::class, 'storeTemplate']);
            Route::post('/admin/notice-templates/import-docx', [ResolutionAndNoticeController::class, 'importDocxTemplate']);
            Route::put('/admin/notice-templates/{template}', [ResolutionAndNoticeController::class, 'updateTemplate']);
            Route::post('/admin/notice-templates/{template}/archive', [ResolutionAndNoticeController::class, 'archiveTemplate']);

            // Custom Firebase & Web Push Broadcast Console (Wing-scoped & Scheduled)
            Route::get('/broadcasts', [PushBroadcastController::class, 'index']);
            Route::get('/broadcasts/audience', [PushBroadcastController::class, 'audience']);
            Route::post('/broadcasts', [PushBroadcastController::class, 'store']);
            Route::post('/broadcasts/{broadcast}/send-now', [PushBroadcastController::class, 'sendNow']);
            Route::post('/broadcasts/{broadcast}/cancel', [PushBroadcastController::class, 'cancel']);
        });
        Route::get('/notices/{notice}/pdf', [ResolutionAndNoticeController::class, 'downloadFormalNoticePdf'])
            ->middleware('perm:notices_self,notices_dispatch,teacher_portal,resolutions_approval,reports_self,reports_all_faculty,ca_payroll_approval');

        // Official Staff Notices (Floor Incharge / Building Incharge / OCS Scheduler / Q & A Manager self-inbox & PDF)
        Route::get('/staff/notices', [StaffNoticeController::class, 'selfIndex'])
            ->middleware('perm:floor_manager,building_incharge,ocs_scheduler,qa_paper_manager,notices_self,notices_dispatch,resolutions_approval');
        Route::post('/staff/notices/{staffNotice}/acknowledge', [StaffNoticeController::class, 'acknowledge'])
            ->middleware('perm:floor_manager,building_incharge,ocs_scheduler,qa_paper_manager,notices_self');
        Route::post('/staff/notices/{staffNotice}/reply', [StaffNoticeController::class, 'reply'])
            ->middleware('perm:floor_manager,building_incharge,ocs_scheduler,qa_paper_manager,notices_self');
        Route::get('/staff/notices/{staffNotice}/pdf', [StaffNoticeController::class, 'downloadPdf'])
            ->middleware('perm:floor_manager,building_incharge,ocs_scheduler,qa_paper_manager,notices_self,notices_dispatch,resolutions_approval');

        // Separate Staff Fault Points & CL Statement System (Floor Incharge / Building Incharge / OCS Scheduler / Q & A Manager; default OFF)
        Route::get('/staff/penalty-summary', [StaffPenaltyController::class, 'selfSummary'])
            ->middleware('perm:floor_manager,building_incharge,ocs_scheduler,qa_paper_manager,notices_dispatch,resolutions_approval');
        Route::get('/staff/penalty-notice/{user}/pdf', [StaffPenaltyController::class, 'downloadNoticePdf'])
            ->middleware('perm:floor_manager,building_incharge,ocs_scheduler,qa_paper_manager,notices_dispatch,resolutions_approval,ca_payroll_approval');
        Route::get('/governance/staff-penalty-rules', [StaffPenaltyController::class, 'rulesIndex'])
            ->middleware('perm:user_access_management,resolutions_approval,notices_dispatch');
        Route::prefix('governance')->middleware('perm:user_access_management,resolutions_approval')->group(function (): void {
            Route::post('/staff-penalty-rules', [StaffPenaltyController::class, 'storeRule']);
            Route::put('/staff-penalty-rules/{rule}', [StaffPenaltyController::class, 'updateRule']);
            Route::get('/staff-penalties', [StaffPenaltyController::class, 'index']);
            Route::post('/staff-penalties', [StaffPenaltyController::class, 'store']);
            Route::post('/staff-penalties/{entry}/waive', [StaffPenaltyController::class, 'waive']);
            Route::post('/staff-penalties/generate-monthly', [StaffPenaltyController::class, 'generateMonthly']);
        });

        // Super Admin User, Role, Module Permission & Operational Policy Settings
        Route::middleware('perm:user_access_management')->prefix('admin')->group(function (): void {
            Route::get('/settings', [SettingsAndGovernanceController::class, 'showAdminSettings']);
            Route::put('/settings', [SettingsAndGovernanceController::class, 'updateSettings']);
            Route::get('/deletion-requests', [ProfileController::class, 'indexDeletionRequests']);
            Route::post('/deletion-requests/{deletionRequest}/review', [ProfileController::class, 'reviewDeletionRequest']);
            Route::post('/action-otp/challenge', [AdminActionOtpController::class, 'challenge'])->middleware('throttle:otp');
        });

        // Academic Head Punctuality Flag Management (5m single / 3d-8m weekly / lunch break late alerts)
        Route::get('/admin/punctuality-flags', [SettingsAndGovernanceController::class, 'indexPunctualityFlags'])
            ->middleware('perm:resolutions_approval,reports_all_faculty,audit_alerts');
        Route::post('/admin/punctuality-flags', [SettingsAndGovernanceController::class, 'storePunctualityFlag'])
            ->middleware('perm:resolutions_approval,notices_dispatch');
        Route::post('/admin/punctuality-flags/{flag}/resolve', [SettingsAndGovernanceController::class, 'resolvePunctualityFlag'])
            ->middleware('perm:resolutions_approval');

        Route::middleware('perm:user_access_management')->prefix('admin/users')->group(function (): void {
            Route::get('/', [AdminUserController::class, 'index']);
            Route::post('/', [AdminUserController::class, 'store']);
            Route::put('/{targetUser}', [AdminUserController::class, 'update']);
            Route::post('/{targetUser}/toggle-active', [AdminUserController::class, 'toggleActive']);
            Route::delete('/{targetUser}', [AdminUserController::class, 'destroy']);
        });

        // Teacher Portal (Own Schedule, History, Resolutions, Notices, PDF)
        Route::prefix('teacher')->group(function (): void {
            Route::get('/schedule', [TeacherPortalController::class, 'schedule'])
                ->middleware('perm:teacher_portal,faculty_dpr,ocs_scheduler,resolutions_approval,reports_self');
            Route::get('/history', [TeacherPortalController::class, 'history'])
                ->middleware('perm:teacher_portal,faculty_dpr,reports_self');
            Route::get('/resolutions', [TeacherPortalController::class, 'resolutions'])
                ->middleware('perm:resolutions_self,resolutions_approval,teacher_portal');
            Route::get('/notices', [TeacherPortalController::class, 'notices'])
                ->middleware('perm:notices_self,notices_dispatch,teacher_portal');
            Route::get('/report-pdf', [TeacherPortalController::class, 'downloadReportPdf'])
                ->middleware('perm:notices_self,reports_self,notices_dispatch,teacher_portal,ocs_scheduler,faculty_dpr');
            Route::get('/penalties', [GovernanceController::class, 'teacherPenalties'])
                ->middleware('perm:teacher_portal,reports_self,resolutions_approval,faculty_dpr');
            Route::get('/penalty-notice-pdf', [TeacherPortalController::class, 'downloadPenaltyNoticePdf'])
                ->middleware('perm:teacher_portal,reports_self,notices_self,resolutions_approval');
            Route::get('/dsp-plans', [TeacherPortalController::class, 'dspPlans'])
                ->middleware('perm:teacher_portal,faculty_dpr,ocs_scheduler,reports_all_faculty');
            Route::post('/dsp-plans', [TeacherPortalController::class, 'submitDspPlan'])
                ->middleware('perm:teacher_portal');
            Route::post('/dsp-change-requests', [TeacherPortalController::class, 'submitDspChangeRequest'])
                ->middleware('perm:teacher_portal');
            Route::get('/weekly-grid', [TeacherPortalController::class, 'weeklyGrid'])
                ->middleware('perm:teacher_portal,faculty_dpr,ocs_scheduler,resolutions_approval,reports_self');
            Route::post('/dpr-tasks/{task}/eod', [TeacherPortalController::class, 'submitEod'])
                ->middleware('perm:teacher_portal');
            Route::post('/eod-report', [TeacherPortalController::class, 'submitDailyReport'])
                ->middleware('perm:teacher_portal');

            // Strictly Teacher-only own submissions & acknowledgements
            Route::post('/resolutions', [TeacherPortalController::class, 'submitResolution'])
                ->middleware(['role:TEACHER', 'perm:resolutions_self']);
            Route::post('/notices/{notice}/acknowledge', [TeacherPortalController::class, 'acknowledgeNotice'])
                ->middleware(['role:TEACHER', 'perm:notices_self']);
            Route::post('/notices/{notice}/reply', [TeacherPortalController::class, 'replyNotice'])
                ->middleware(['role:TEACHER', 'perm:notices_self']);
        });

        // Floor / House Manager & Building Incharge Monitoring Queue, Escalations, Warnings & Accountability Report
        Route::prefix('floor')->middleware('perm:floor_manager,building_incharge')->group(function (): void {
            Route::get('/queue', [FloorMonitoringController::class, 'queue']);
            Route::post('/dpr-tasks/{task}/mark-waiting', [FloorMonitoringController::class, 'markWaiting']);
            Route::post('/dpr-tasks/{task}/log', [FloorMonitoringController::class, 'logTask']);
            Route::post('/dpr-tasks/{task}/escalate-missed', [FloorMonitoringController::class, 'escalateMissed']);
            Route::post('/warnings/{warning}/acknowledge', [FloorMonitoringController::class, 'acknowledgeWarning']);
        });
        Route::get('/floor/warnings', [FloorMonitoringController::class, 'warningsIndex'])
            ->middleware('perm:floor_manager,building_incharge,reports_all_faculty,audit_alerts');
        Route::post('/floor/warnings', [FloorMonitoringController::class, 'storeWarning'])
            ->middleware('perm:building_incharge,user_access_management');
        Route::get('/floor/weekly-report', [FloorMonitoringController::class, 'weeklyReport'])
            ->middleware('perm:floor_manager,building_incharge,reports_all_faculty,audit_alerts');

        // Academic Governance Hub: DSP Plans, Negative Penalty Ledger, Leaves & Floor Coverage, Scheduler Compliance, Birthdays
        Route::prefix('governance')->group(function (): void {
            Route::middleware('perm:ocs_scheduler,faculty_dpr,reports_all_faculty,user_access_management,teacher_portal,floor_manager,building_incharge,ca_payroll_approval')->group(function (): void {
                Route::get('/calendar-days', [AcademicCalendarController::class, 'indexCalendarDays']);
                Route::get('/calendar-days/summary', [AcademicCalendarController::class, 'calendarSummary']);
            });
            Route::middleware('perm:ocs_scheduler,faculty_dpr,reports_all_faculty,user_access_management')->group(function (): void {
                Route::get('/dsp', [GovernanceController::class, 'indexDsp']);
                Route::get('/dsp/subject-comparison', [GovernanceController::class, 'dspSubjectComparison']);
                Route::get('/dsp/schedule-preview', [GovernanceController::class, 'dspSchedulePreview']);
                Route::get('/dsp/batch-overview', [GovernanceController::class, 'dspBatchOverview']);
                Route::get('/dsp-change-requests', [GovernanceController::class, 'indexDspChangeRequests']);
            });
            Route::middleware('perm:ocs_scheduler,faculty_dpr,user_access_management')->group(function (): void {
                Route::post('/dsp', [GovernanceController::class, 'storeDsp']);
                Route::post('/dsp/{plan}/assign-batch', [GovernanceController::class, 'assignMasterDspToBatch']);
                Route::post('/dsp/{plan}/sync-linked', [GovernanceController::class, 'syncMasterDspToLinked']);
                Route::post('/dsp/{plan}/lectures', [GovernanceController::class, 'appendDspLecture']);
                Route::post('/dsp/{plan}/recompute', [GovernanceController::class, 'recomputeDsp']);
            });
            Route::middleware('perm:ocs_scheduler,user_access_management')->group(function (): void {
                Route::put('/dsp/{plan}/approve', [GovernanceController::class, 'approveDsp']);
                Route::put('/dsp/{plan}/archive', [GovernanceController::class, 'archiveDsp']);
                Route::post('/dsp-change-requests/{changeRequest}/review', [GovernanceController::class, 'reviewDspChangeRequest']);
                Route::post('/calendar-days', [AcademicCalendarController::class, 'storeCalendarDay']);
                Route::post('/calendar-days/load-fixed-holidays', [AcademicCalendarController::class, 'loadFixedHolidays']);
                Route::put('/calendar-days/{calendarDay}', [AcademicCalendarController::class, 'updateCalendarDay']);
                Route::post('/calendar-days/{calendarDay}/archive', [AcademicCalendarController::class, 'archiveCalendarDay']);
                Route::post('/calendar-days/{calendarDay}/restore', [AcademicCalendarController::class, 'restoreCalendarDay']);
                Route::delete('/calendar-days/{calendarDay}', [AcademicCalendarController::class, 'destroyCalendarDay']);
            });

            Route::middleware('perm:faculty_dpr,ocs_scheduler,resolutions_approval,user_access_management,notices_dispatch')->group(function (): void {
                Route::get('/penalty-rules/selectable', [GovernanceController::class, 'selectablePenaltyRules']);
                Route::post('/penalties/submit-from-dpr', [GovernanceController::class, 'submitPenaltyFromDpr']);
            });

            Route::middleware('perm:resolutions_approval,user_access_management')->group(function (): void {
                Route::get('/penalty-rules', [GovernanceController::class, 'penaltyRules']);
                Route::post('/penalty-rules', [GovernanceController::class, 'storePenaltyRule']);
                Route::put('/penalty-rules/{penaltyRule}', [GovernanceController::class, 'updatePenaltyRule']);
                Route::get('/penalties', [GovernanceController::class, 'indexPenalties']);
                Route::post('/penalties', [GovernanceController::class, 'storePenalty']);
                Route::post('/penalties/{entry}/approve', [GovernanceController::class, 'approvePenalty']);
                Route::post('/penalties/{entry}/issue-notice', [GovernanceController::class, 'issueNoticeForPenalty']);
                Route::post('/penalties/{entry}/reject', [GovernanceController::class, 'rejectPenalty']);
                Route::post('/penalties/{entry}/waive', [GovernanceController::class, 'waivePenalty']);
                Route::post('/penalties/monthly-generate', [GovernanceController::class, 'generateMonthlyPenalties']);
                Route::post('/penalties/send-to-ca', [GovernanceController::class, 'sendMonthlyToCa']);
            });

            Route::middleware('perm:ocs_scheduler,building_incharge,user_access_management,reports_all_faculty')->group(function (): void {
                Route::get('/leaves', [GovernanceController::class, 'indexLeaves']);
                Route::post('/leaves', [GovernanceController::class, 'storeLeave']);
                Route::put('/leaves/{leave}/status', [GovernanceController::class, 'updateLeaveStatus']);
                Route::get('/floor-coverage', [GovernanceController::class, 'indexFloorCoverage']);
                Route::post('/floor-coverage', [GovernanceController::class, 'storeFloorCoverage']);
                Route::post('/floor-coverage/flag-uncovered', [GovernanceController::class, 'flagUncoveredFloors']);
                Route::post('/staff-coverage', [GovernanceController::class, 'storeStaffCoverage']);
                Route::post('/staff-coverage/{override}/deactivate', [GovernanceController::class, 'deactivateStaffCoverage']);
            });

            Route::get('/scheduler-compliance', [GovernanceController::class, 'schedulerCompliance'])
                ->middleware('perm:ocs_scheduler,reports_all_faculty,audit_alerts,user_access_management');
            Route::get('/birthdays', [GovernanceController::class, 'birthdays'])
                ->middleware('perm:ocs_scheduler,reports_all_faculty,audit_alerts,user_access_management,profile_directory');
        });

        // CA / Accounts Monthly CL Deduction Review, Carry-Forward Verification & Approval
        Route::prefix('ca')->group(function (): void {
            Route::get('/ledgers', [CaAccountsController::class, 'indexLedgers'])
                ->middleware('perm:ca_payroll_approval,reports_all_faculty');
            Route::post('/ledgers/{ledger}/review', [CaAccountsController::class, 'reviewLedger'])
                ->middleware('perm:ca_payroll_approval');
            Route::post('/ledgers/approve-month', [CaAccountsController::class, 'approveMonth'])
                ->middleware('perm:ca_payroll_approval');
            Route::get('/ledgers/{ledger}/notice-pdf', [CaAccountsController::class, 'downloadNoticePdf'])
                ->middleware('perm:ca_payroll_approval,teacher_portal,notices_self,reports_self,reports_all_faculty');
            Route::get('/summary-pdf', [CaAccountsController::class, 'downloadSummaryPdf'])
                ->middleware('perm:ca_payroll_approval,reports_all_faculty');
            Route::get('/export-csv', [CaAccountsController::class, 'exportCsv'])
                ->middleware('perm:ca_payroll_approval,reports_all_faculty');

            // Staff Monthly CL & Fault Statements (Floor Incharge / Building Incharge / OCS Scheduler)
            Route::get('/staff-ledgers', [StaffPenaltyController::class, 'caLedgersIndex'])
                ->middleware('perm:ca_payroll_approval,reports_all_faculty');
            Route::post('/staff-ledgers/send-to-ca', [StaffPenaltyController::class, 'sendStaffMonthlyToCa'])
                ->middleware('perm:user_access_management');
            Route::post('/staff-ledgers/{ledger}/review', [StaffPenaltyController::class, 'reviewStaffCaLedger'])
                ->middleware('perm:ca_payroll_approval');
        });

        // Standalone Question Paper Preparation & Q & A Manager Approval System
        Route::prefix('question-papers')->group(function (): void {
            Route::get('/', [\App\Http\Controllers\Api\QuestionPaperTaskController::class, 'index'])
                ->middleware('perm:qa_paper_manager,teacher_portal,faculty_dpr,notices_dispatch,ocs_scheduler,reports_all_faculty,reports_self');
            Route::get('/report', [\App\Http\Controllers\Api\QuestionPaperTaskController::class, 'report'])
                ->middleware('perm:qa_paper_manager,teacher_portal,faculty_dpr,notices_dispatch,ocs_scheduler,reports_all_faculty,reports_self');
            Route::get('/export-csv', [\App\Http\Controllers\Api\QuestionPaperTaskController::class, 'exportCsv'])
                ->middleware('perm:qa_paper_manager,teacher_portal,faculty_dpr,notices_dispatch,ocs_scheduler,reports_all_faculty,reports_self');
            Route::post('/', [\App\Http\Controllers\Api\QuestionPaperTaskController::class, 'store'])
                ->middleware('perm:faculty_dpr,notices_dispatch,ocs_scheduler');
            Route::put('/{task}', [\App\Http\Controllers\Api\QuestionPaperTaskController::class, 'update'])
                ->middleware('perm:faculty_dpr,notices_dispatch,ocs_scheduler');
            Route::post('/{task}/submit', [\App\Http\Controllers\Api\QuestionPaperTaskController::class, 'submit'])
                ->middleware('perm:teacher_portal,faculty_dpr,notices_dispatch,ocs_scheduler');
            // Final approval & return-for-revision strictly gated by Q & A Manager permission
            Route::post('/{task}/approve', [\App\Http\Controllers\Api\QuestionPaperTaskController::class, 'approve'])
                ->middleware('perm:qa_paper_manager');
            Route::post('/{task}/verify', [\App\Http\Controllers\Api\QuestionPaperTaskController::class, 'verify'])
                ->middleware('perm:qa_paper_manager');
            Route::post('/{task}/request-changes', [\App\Http\Controllers\Api\QuestionPaperTaskController::class, 'requestChanges'])
                ->middleware('perm:qa_paper_manager');
            Route::post('/{task}/corrections', [\App\Http\Controllers\Api\QuestionPaperTaskController::class, 'recordCorrection'])
                ->middleware('perm:qa_paper_manager,faculty_dpr,notices_dispatch,ocs_scheduler');
            Route::post('/{task}/cancel', [\App\Http\Controllers\Api\QuestionPaperTaskController::class, 'cancel'])
                ->middleware('perm:faculty_dpr,notices_dispatch,ocs_scheduler');
        });
    });

    require app_path('SupportDesk/routes.php');
    require app_path('DomainMail/routes.php');
});
