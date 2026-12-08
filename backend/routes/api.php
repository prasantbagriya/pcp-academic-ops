<?php

declare(strict_types=1);

use App\Http\Controllers\Api\AnalyticsController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\FacultyDprController;
use App\Http\Controllers\Api\FloorMonitoringController;
use App\Http\Controllers\Api\MetaController;
use App\Http\Controllers\Api\OcsMatrixController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\ResolutionAndNoticeController;
use App\Http\Controllers\Api\TeacherPortalController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('/health', fn () => response()->json(['success' => true, 'service' => 'pcp-academic-ops-api']));

    Route::get('/auth/client-config', [AuthController::class, 'clientConfig']);
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::post('/auth/forgot-password/send-email-otp', [AuthController::class, 'sendEmailResetOtp'])->middleware('throttle:otp');
    Route::post('/auth/forgot-password/verify-email-reset', [AuthController::class, 'verifyEmailResetOtp'])->middleware('throttle:otp');
    Route::post('/auth/forgot-password/phone-lookup', [AuthController::class, 'phoneLookup'])->middleware('throttle:otp');
    Route::post('/auth/forgot-password/firebase-phone-reset', [AuthController::class, 'resetPasswordWithFirebasePhone'])->middleware('throttle:otp');

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::post('/push-subscriptions', [AuthController::class, 'subscribePush']);
        Route::post('/push-subscriptions/test', [AuthController::class, 'testPush']);

        Route::get('/meta/bootstrap', [MetaController::class, 'bootstrap']);
        Route::get('/notifications', [AnalyticsController::class, 'notifications']);

        // Shared bio-data & full staff/faculty profile directory (all authenticated roles)
        Route::get('/profile', [ProfileController::class, 'me']);
        Route::put('/profile', [ProfileController::class, 'updateMe']);
        Route::get('/profiles', [ProfileController::class, 'directory']);
        Route::get('/profiles/{kind}/{id}', [ProfileController::class, 'show'])
            ->whereIn('kind', ['user', 'faculty']);

        // Visual + Tabular Reports & Exports (strictly role-scoped inside ReportBuilderService)
        Route::get('/reports/overview', [ReportController::class, 'overview']);
        Route::get('/reports/export-csv', [ReportController::class, 'exportCsv']);
        Route::get('/reports/master-pdf', [ReportController::class, 'masterPdf'])
            ->middleware('role:ADMIN_HEAD,FLOOR_INCHARGE');

        // Shared schedule / faculty views
        Route::get('/ocs/matrix', [OcsMatrixController::class, 'matrix'])
            ->middleware('role:ADMIN_HEAD,FLOOR_INCHARGE');
        Route::get('/faculty/{faculty}/dpr', [FacultyDprController::class, 'show']);

        // Admin / Academic Head operations
        Route::middleware('role:ADMIN_HEAD')->group(function (): void {
            Route::post('/ocs/slots/check-clash', [OcsMatrixController::class, 'checkClash']);
            Route::post('/ocs/slots', [OcsMatrixController::class, 'store']);
            Route::put('/ocs/slots/{ocsSlot}', [OcsMatrixController::class, 'update']);
            Route::delete('/ocs/slots/{ocsSlot}', [OcsMatrixController::class, 'destroy']);
            Route::post('/ocs/publish', [OcsMatrixController::class, 'publish']);

            Route::post('/faculty/{faculty}/dpr-tasks', [FacultyDprController::class, 'storeTask']);
            Route::delete('/dpr-tasks/{task}', [FacultyDprController::class, 'destroyTask']);
            Route::get('/faculty/{faculty}/report-pdf', [ResolutionAndNoticeController::class, 'facultyReportPdf']);

            Route::get('/analytics/daily', [AnalyticsController::class, 'daily']);
            Route::get('/exports/daily-excel', [AnalyticsController::class, 'exportDailyExcel']);
            Route::get('/imports', [AnalyticsController::class, 'imports']);
            Route::post('/imports/legacy-excel', [AnalyticsController::class, 'uploadLegacyWorkbook']);

            Route::get('/admin/resolutions', [ResolutionAndNoticeController::class, 'indexResolutions']);
            Route::post('/admin/resolutions/{objection}/resolve', [ResolutionAndNoticeController::class, 'resolve']);
            Route::get('/admin/notices', [ResolutionAndNoticeController::class, 'indexNotices']);
            Route::post('/admin/notices', [ResolutionAndNoticeController::class, 'storeNotice']);
            Route::put('/profiles/{kind}/{id}', [ProfileController::class, 'updateTarget'])
                ->whereIn('kind', ['user', 'faculty']);
        });

        // Teacher Portal (Mobile / PWA)
        Route::prefix('teacher')->middleware('role:TEACHER,ADMIN_HEAD')->group(function (): void {
            Route::get('/schedule', [TeacherPortalController::class, 'schedule']);
            Route::get('/history', [TeacherPortalController::class, 'history']);
            Route::get('/resolutions', [TeacherPortalController::class, 'resolutions']);
            Route::get('/notices', [TeacherPortalController::class, 'notices']);
            Route::get('/report-pdf', [TeacherPortalController::class, 'downloadReportPdf']);
            Route::post('/dpr-tasks/{task}/eod', [TeacherPortalController::class, 'submitEod']);
        });

        // Strictly Teacher-only actions (Admin/Floor cannot submit resolutions or acknowledge on teacher's behalf)
        Route::prefix('teacher')->middleware('role:TEACHER')->group(function (): void {
            Route::post('/resolutions', [TeacherPortalController::class, 'submitResolution']);
            Route::post('/notices/{notice}/acknowledge', [TeacherPortalController::class, 'acknowledgeNotice']);
        });

        // Floor / House Incharge Campus-Scoped Monitoring Queue
        Route::prefix('floor')->middleware('role:FLOOR_INCHARGE,ADMIN_HEAD')->group(function (): void {
            Route::get('/queue', [FloorMonitoringController::class, 'queue']);
            Route::post('/dpr-tasks/{task}/log', [FloorMonitoringController::class, 'logTask']);
        });
    });
});
