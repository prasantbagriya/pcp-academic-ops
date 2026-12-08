<?php

declare(strict_types=1);

use App\Http\Controllers\Api\AnalyticsController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\FacultyDprController;
use App\Http\Controllers\Api\FloorMonitoringController;
use App\Http\Controllers\Api\MetaController;
use App\Http\Controllers\Api\OcsMatrixController;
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

            Route::get('/analytics/daily', [AnalyticsController::class, 'daily']);
            Route::get('/exports/daily-excel', [AnalyticsController::class, 'exportDailyExcel']);
            Route::get('/imports', [AnalyticsController::class, 'imports']);
            Route::post('/imports/legacy-excel', [AnalyticsController::class, 'uploadLegacyWorkbook']);
        });

        // Teacher Portal (Mobile / PWA)
        Route::prefix('teacher')->middleware('role:TEACHER,ADMIN_HEAD')->group(function (): void {
            Route::get('/schedule', [TeacherPortalController::class, 'schedule']);
            Route::post('/dpr-tasks/{task}/eod', [TeacherPortalController::class, 'submitEod']);
        });

        // Floor Incharge Campus-Scoped Monitoring Queue
        Route::prefix('floor')->middleware('role:FLOOR_INCHARGE,ADMIN_HEAD')->group(function (): void {
            Route::get('/queue', [FloorMonitoringController::class, 'queue']);
            Route::post('/dpr-tasks/{task}/log', [FloorMonitoringController::class, 'logTask']);
        });
    });
});
