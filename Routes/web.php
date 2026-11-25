<?php

use Illuminate\Support\Facades\Route;
use Modules\Appointments\Http\Controllers\GoogleOAuthController;
use Modules\Appointments\Http\Controllers\PublicBookingController;

Route::middleware(['web'])->group(function () {
    // Google Calendar OAuth (Staff & Admins)
    Route::middleware(['auth', 'admin.access'])
        ->prefix('admin/appointments/oauth/google')
        ->name('appointments.google.')
        ->group(function () {
            Route::get('/redirect', [GoogleOAuthController::class, 'redirect'])->name('redirect');
            Route::get('/callback', [GoogleOAuthController::class, 'callback'])->name('callback');
            Route::post('/disconnect', [GoogleOAuthController::class, 'disconnect'])->name('disconnect');
        });

    // Public Appointments API
    Route::middleware(['module:appointments'])
        ->prefix('appointments')
        ->name('appointments.public.')
        ->group(function () {
            Route::get('/{slug}/slots', [PublicBookingController::class, 'getSlots'])
                ->middleware('throttle:60,1')
                ->name('slots');
            Route::post('/{slug}/book', [PublicBookingController::class, 'store'])
                ->middleware('throttle:15,1')
                ->name('book');
            Route::get('/{referenceCode}/invite.ics', [PublicBookingController::class, 'downloadIcs'])
                ->middleware('throttle:30,1')
                ->name('ics');
            Route::post('/{referenceCode}/cancel', [PublicBookingController::class, 'cancel'])
                ->middleware('throttle:15,1')
                ->name('cancel');
        });
});
