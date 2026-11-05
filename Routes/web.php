<?php

use Illuminate\Support\Facades\Route;
use Modules\Appointments\Http\Controllers\GoogleOAuthController;
use Modules\Appointments\Http\Controllers\PublicBookingController;

Route::middleware(['web'])->group(function () {
    // Google Calendar OAuth (Staff & Admins)
    Route::middleware(['auth'])->prefix('admin/appointments/oauth/google')->name('appointments.google.')->group(function () {
        Route::get('/redirect', [GoogleOAuthController::class, 'redirect'])->name('redirect');
        Route::get('/callback', [GoogleOAuthController::class, 'callback'])->name('callback');
        Route::post('/disconnect', [GoogleOAuthController::class, 'disconnect'])->name('disconnect');
    });

    // Public Appointments API
    Route::prefix('appointments')->name('appointments.public.')->group(function () {
        Route::get('/{slug}/slots', [PublicBookingController::class, 'getSlots'])->name('slots');
        Route::post('/{slug}/book', [PublicBookingController::class, 'store'])->name('book');
        Route::get('/{referenceCode}/invite.ics', [PublicBookingController::class, 'downloadIcs'])->name('ics');
        Route::post('/{referenceCode}/cancel', [PublicBookingController::class, 'cancel'])->name('cancel');
    });
});
