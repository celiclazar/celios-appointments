<?php

use Illuminate\Support\Facades\Route;
use Modules\Appointments\Http\Controllers\Api\V1\AppointmentApiController;

Route::prefix('v1')->middleware(['module:appointments'])->group(function () {
    // Public / Headless Booking Discovery & Submission
    Route::prefix('appointments')->name('api.v1.appointments.')->group(function () {
        Route::get('/types', [AppointmentApiController::class, 'types'])
            ->middleware('throttle:60,1')
            ->name('types');
        Route::get('/{slug}/slots', [AppointmentApiController::class, 'slots'])
            ->middleware('throttle:60,1')
            ->name('slots');
        Route::post('/{slug}/book', [AppointmentApiController::class, 'book'])
            ->middleware('throttle:15,1')
            ->name('book');
    });

    // Sanctum-Authenticated Customer Self-Service Endpoints
    Route::middleware(['auth:sanctum'])
        ->prefix('my-appointments')
        ->name('api.v1.my_appointments.')
        ->group(function () {
            Route::get('/', [AppointmentApiController::class, 'myAppointments'])
                ->name('index');
            Route::post('/{referenceCode}/cancel', [AppointmentApiController::class, 'cancelOwn'])
                ->middleware('throttle:15,1')
                ->name('cancel');
            Route::post('/{referenceCode}/reschedule', [AppointmentApiController::class, 'rescheduleOwn'])
                ->middleware('throttle:15,1')
                ->name('reschedule');
        });

    // Sanctum-Authenticated Admin & Staff Management Endpoints
    Route::middleware(['auth:sanctum', 'admin.access'])
        ->prefix('admin')
        ->name('api.v1.admin.')
        ->group(function () {
            Route::get('/appointments', [AppointmentApiController::class, 'index'])->name('appointments.index');
            Route::post('/appointments', [AppointmentApiController::class, 'store'])->name('appointments.store');
            Route::get('/appointments/{appointment}', [AppointmentApiController::class, 'show'])->name('appointments.show');
            Route::patch('/appointments/{appointment}', [AppointmentApiController::class, 'update'])->name('appointments.update');
            Route::post('/appointments/{appointment}/confirm', [AppointmentApiController::class, 'confirm'])->name('appointments.confirm');
            Route::post('/appointments/{appointment}/cancel', [AppointmentApiController::class, 'cancel'])->name('appointments.cancel');
            Route::post('/appointments/{appointment}/reschedule', [AppointmentApiController::class, 'reschedule'])->name('appointments.reschedule');
            Route::delete('/appointments/{appointment}', [AppointmentApiController::class, 'destroy'])->name('appointments.destroy');

            Route::get('/appointment-types', [AppointmentApiController::class, 'indexTypes'])->name('appointment_types.index');
            Route::post('/appointment-types', [AppointmentApiController::class, 'storeType'])->name('appointment_types.store');
            Route::get('/appointment-types/{appointmentType}', [AppointmentApiController::class, 'showType'])->name('appointment_types.show');
            Route::put('/appointment-types/{appointmentType}', [AppointmentApiController::class, 'updateType'])->name('appointment_types.update');
            Route::delete('/appointment-types/{appointmentType}', [AppointmentApiController::class, 'destroyType'])->name('appointment_types.destroy');
        });
});
