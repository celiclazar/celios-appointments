<?php

namespace Modules\Appointments\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AppointmentSchedule extends Model
{
    use HasFactory;

    protected $table = 'appointment_schedules';

    protected $fillable = [
        'user_id',
        'name',
        'timezone',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function periods(): HasMany
    {
        return $this->hasMany(AppointmentSchedulePeriod::class, 'schedule_id')->orderBy('day_of_week')->orderBy('start_time');
    }

    public function overrides(): HasMany
    {
        return $this->hasMany(AppointmentScheduleOverride::class, 'schedule_id')->orderBy('date');
    }
}
