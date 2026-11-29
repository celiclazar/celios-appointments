<?php

namespace Modules\Appointments\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AppointmentSchedulePeriod extends Model
{
    use HasFactory;

    protected $table = 'appointment_schedule_periods';

    protected $fillable = [
        'schedule_id',
        'day_of_week',
        'start_time',
        'end_time',
    ];

    protected $casts = [
        'day_of_week' => 'integer',
    ];

    /**
     * @return BelongsTo<AppointmentSchedule, $this>
     */
    public function schedule(): BelongsTo
    {
        return $this->belongsTo(AppointmentSchedule::class, 'schedule_id');
    }

    public function getDayNameAttribute(): string
    {
        $days = [
            0 => __('appointments.day_sunday'),
            1 => __('appointments.day_monday'),
            2 => __('appointments.day_tuesday'),
            3 => __('appointments.day_wednesday'),
            4 => __('appointments.day_thursday'),
            5 => __('appointments.day_friday'),
            6 => __('appointments.day_saturday'),
        ];

        return $days[$this->day_of_week] ?? 'Unknown';
    }
}
