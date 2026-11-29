<?php

namespace Modules\Appointments\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\Appointments\Models\Appointment;

class AppointmentConfirmed
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public Appointment $appointment,
        public string $confirmedBy = 'admin'
    ) {}
}
