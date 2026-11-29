<?php

namespace Modules\Appointments\Models;

use Carbon\Carbon;
use Celios\Core\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Appointments\Services\CalendarSyncManager;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class Appointment extends Model
{
    use HasFactory, LogsActivity;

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

    protected $hidden = [
        'manage_token',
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
                $appointment->reference_code = static::generateUniqueReferenceCode();
            }

            if (empty($appointment->manage_token)) {
                $appointment->manage_token = bin2hex(random_bytes(24));
            }
        });

        static::deleted(function (Appointment $appointment) {
            if ($appointment->host_user_id && $appointment->external_event_id) {
                $snapshot = $appointment->replicate();
                $snapshot->exists = false;
                $snapshot->host_user_id = $appointment->host_user_id;
                $snapshot->external_event_id = $appointment->external_event_id;
                $snapshot->external_calendar_type = $appointment->external_calendar_type;

                app(CalendarSyncManager::class)->removeAppointment($snapshot);
            }
        });
    }

    public static function generateUniqueReferenceCode(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $maxIndex = strlen($alphabet) - 1;

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $suffix = '';
            for ($i = 0; $i < 8; $i++) {
                $suffix .= $alphabet[random_int(0, $maxIndex)];
            }

            $code = 'APT-'.$suffix;
            if (! static::query()->where('reference_code', $code)->exists()) {
                return $code;
            }
        }

        return 'APT-'.strtoupper(bin2hex(random_bytes(5)));
    }

    /**
     * @return array<string, string>
     */
    public static function statuses(): array
    {
        return [
            self::STATUS_PENDING => __('appointments.status_pending'),
            self::STATUS_CONFIRMED => __('appointments.status_confirmed'),
            self::STATUS_COMPLETED => __('appointments.status_completed'),
            self::STATUS_CANCELLED => __('appointments.status_cancelled'),
            self::STATUS_NO_SHOW => __('appointments.status_no_show'),
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'appointment_type_id',
                'host_user_id',
                'start_at',
                'end_at',
                'status',
                'cancellation_reason',
                'cancelled_by',
            ])
            ->logOnlyDirty()
            ->useLogName('Appointments')
            ->setDescriptionForEvent(fn (string $eventName) => "Appointment {$this->reference_code} was {$eventName}");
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

    public function isActiveBooking(): bool
    {
        return in_array($this->status, [self::STATUS_PENDING, self::STATUS_CONFIRMED], true);
    }

    public function canBeCancelled(): bool
    {
        return $this->canBeCancelledBy('customer');
    }

    public function canBeCancelledBy(string $actor = 'customer'): bool
    {
        if (! $this->isActiveBooking()) {
            return false;
        }

        if (in_array($actor, ['admin', 'host'], true)) {
            return true;
        }

        if (! $this->start_at) {
            return false;
        }

        $cutoffHours = max(
            0,
            (int) ($this->appointmentType->cancellation_cutoff_hours ?? config('appointments.cancellation_cutoff_hours', 24))
        );

        return Carbon::now()->addHours($cutoffHours)->lte($this->start_at);
    }

    public function canBeRescheduled(): bool
    {
        return $this->canBeRescheduledBy('customer');
    }

    public function canBeRescheduledBy(string $actor = 'customer'): bool
    {
        return $this->canBeCancelledBy($actor);
    }

    public function hasValidManageToken(?string $token): bool
    {
        return is_string($token)
            && $token !== ''
            && is_string($this->manage_token)
            && $this->manage_token !== ''
            && hash_equals($this->manage_token, $token);
    }
}
