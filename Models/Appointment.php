<?php

namespace Modules\Appointments\Models;

use Carbon\Carbon;
use Celios\Core\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use Modules\Appointments\Services\CalendarSyncManager;

class Appointment extends Model
{
    use HasFactory;

    protected $table = 'appointments';

    public const STATUS_PENDING = 'pending';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_NO_SHOW = 'no_show';

    public const STATUS_RESCHEDULED = 'rescheduled';

    protected $fillable = [
        'reference_code',
        'appointment_type_id',
        'host_user_id',
        'customer_user_id',
        'customer_name',
        'customer_email',
        'customer_phone',
        'start_at',
        'end_at',
        'status',
        'intake_data',
        'admin_notes',
        'customer_notes',
        'meeting_url',
        'external_event_id',
        'external_calendar_type',
        'cancellation_reason',
        'cancelled_at',
        'cancelled_by',
        'manage_token',
        'rescheduled_from_id',
    ];

    protected $casts = [
        'start_at' => 'datetime',
        'end_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'intake_data' => 'array',
    ];

    protected static function booted(): void
    {
        static::creating(function (Appointment $appointment) {
            if (empty($appointment->reference_code)) {
                $appointment->reference_code = 'APT-'.strtoupper(Str::random(6));
            }

            if (empty($appointment->manage_token)) {
                $appointment->manage_token = Str::random(40);
            }
        });

        static::deleting(function (Appointment $appointment) {
            if ($appointment->host_user_id && $appointment->external_event_id) {
                app(CalendarSyncManager::class)->removeAppointment($appointment);
            }
        });
    }

    /**
     * @return BelongsTo<AppointmentType, $this>
     */
    public function appointmentType(): BelongsTo
    {
        return $this->belongsTo(AppointmentType::class, 'appointment_type_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function hostUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'host_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function customerUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_user_id');
    }

    /**
     * @return BelongsTo<Appointment, $this>
     */
    public function rescheduledFrom(): BelongsTo
    {
        return $this->belongsTo(Appointment::class, 'rescheduled_from_id');
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }

    public function isConfirmed(): bool
    {
        return $this->status === self::STATUS_CONFIRMED;
    }

    public function isCancelled(): bool
    {
        return $this->status === self::STATUS_CANCELLED;
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }

    public function canBeCancelled(): bool
    {
        if ($this->isCancelled() || $this->isCompleted()) {
            return false;
        }

        $cutoffHours = $this->appointmentType->cancellation_cutoff_hours ?? 24;

        return Carbon::now()->addHours($cutoffHours)->lte($this->start_at);
    }

    public function canBeRescheduled(): bool
    {
        return $this->canBeCancelled();
    }
}
