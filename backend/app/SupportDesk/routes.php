<?php

declare(strict_types=1);

use App\SupportDesk\Controllers\SupportTicketController;
use Illuminate\Support\Facades\Route;

// Completely isolated Support & Bug Desk API surface (no dependency on school module routes).
Route::prefix('support-desk')->group(function (): void {
    Route::post('/public-tickets', [SupportTicketController::class, 'storePublic'])->middleware('throttle:public-tickets');

    Route::middleware(['auth:sanctum', 'active', 'throttle:api'])->group(function (): void {
        Route::post('/tickets', [SupportTicketController::class, 'store'])->middleware('throttle:support-tickets');

        Route::middleware('perm:support_owner_panel')->prefix('admin')->group(function (): void {
            Route::get('/tickets', [SupportTicketController::class, 'ownerIndex']);
            Route::patch('/tickets/{ticket}', [SupportTicketController::class, 'ownerUpdate']);
            Route::get('/tickets/{ticket}/screenshot', [SupportTicketController::class, 'ownerScreenshot']);
            Route::delete('/tickets/{ticket}', [SupportTicketController::class, 'ownerDestroy']);
        });
    });
});
