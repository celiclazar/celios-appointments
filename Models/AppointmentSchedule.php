<?php

namespace Modules\Appointments\Models;

use Celios\Core\Models\User;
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

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<AppointmentSchedulePeriod, $this>
     */
    public function periods(): HasMany
    {
        return $this->hasMany(AppointmentSchedulePeriod::class, 'schedule_id')->orderBy('day_of_week')->orderBy('start_time');
    }

    /**
     * @return HasMany<AppointmentScheduleOverride, $this>
     */
    public function overrides(): HasMany
    {
        return $this->hasMany(AppointmentScheduleOverride::class, 'schedule_id')->orderBy('date');
    }

    public function getEffectiveTimezone(): string
    {
        $tz = is_string($this->timezone) ? trim($this->timezone) : '';
        if ($tz !== '' && in_array($tz, timezone_identifiers_list(), true)) {
            return $tz;
        }

        return (string) config('app.timezone', 'UTC');
    }
}
