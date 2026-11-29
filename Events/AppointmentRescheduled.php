<?php

namespace Modules\Appointments\Events;

use Carbon\CarbonInterface;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\Appointments\Models\Appointment;

class AppointmentRescheduled
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public Appointment $appointment,
        public CarbonInterface $previousStartAt,
        public string $rescheduledBy = 'customer'
    ) {}
}
