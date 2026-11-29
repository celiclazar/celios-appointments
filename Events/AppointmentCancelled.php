<?php

namespace Modules\Appointments\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\Appointments\Models\Appointment;

class AppointmentCancelled
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public Appointment $appointment,
        public ?string $reason = null,
        public string $cancelledBy = 'customer'
    ) {}
}
