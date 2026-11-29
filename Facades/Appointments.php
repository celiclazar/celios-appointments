<?php

namespace Modules\Appointments\Facades;

use Illuminate\Support\Facades\Facade;
use Modules\Appointments\Services\BookingService;

/**
 * @method static \Modules\Appointments\Models\Appointment createBooking(array $data)
 * @method static \Modules\Appointments\Models\Appointment confirmBooking(\Modules\Appointments\Models\Appointment $appointment, string $confirmedBy = 'admin')
 * @method static \Modules\Appointments\Models\Appointment rescheduleBooking(\Modules\Appointments\Models\Appointment $appointment, \Carbon\Carbon $newStart, ?string $rescheduledBy = 'customer')
 * @method static bool cancelBooking(\Modules\Appointments\Models\Appointment $appointment, ?string $reason = null, string $cancelledBy = 'customer')
 *
 * @see BookingService
 */
class Appointments extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return 'appointments';
    }
}
