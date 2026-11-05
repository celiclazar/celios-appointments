<?php

namespace Modules\Appointments\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AppointmentScheduleOverride extends Model
{
    use HasFactory;

    protected $table = 'appointment_schedule_overrides';

    protected $fillable = [
        'schedule_id',
        'date',
        'is_unavailable',
        'custom_periods',
        'reason',
    ];

    protected $casts = [
        'date' => 'date',
        'is_unavailable' => 'boolean',
        'custom_periods' => 'array',
    ];

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(AppointmentSchedule::class, 'schedule_id');
    }
}
