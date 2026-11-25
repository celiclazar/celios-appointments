<?php

namespace Modules\Appointments\Models;

use Celios\Core\Traits\HasLocalizedDisplay;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Translatable\HasTranslations;

class AppointmentType extends Model
{
    use HasFactory, HasLocalizedDisplay, HasTranslations;

    protected $table = 'appointment_types';

    protected $fillable = [
        'title',
        'slug',
        'description',
        'duration_minutes',
        'slot_step_minutes',
        'buffer_before_minutes',
        'buffer_after_minutes',
        'color',
        'price',
        'currency',
        'capacity',
        'location_type',
        'location_details',
        'min_booking_notice_hours',
        'max_booking_ahead_days',
        'cancellation_cutoff_hours',
        'custom_fields',
        'requires_confirmation',
        'is_active',
    ];

    public $translatable = [
        'title',
        'description',
    ];

    protected $attributes = [
        'duration_minutes' => 30,
        'slot_step_minutes' => 30,
        'buffer_before_minutes' => 0,
        'buffer_after_minutes' => 10,
        'color' => '#4474bf',
        'currency' => 'EUR',
        'capacity' => 1,
        'location_type' => 'in_person',
        'min_booking_notice_hours' => 2,
        'max_booking_ahead_days' => 60,
        'cancellation_cutoff_hours' => 24,
        'requires_confirmation' => false,
        'is_active' => true,
    ];

    protected $casts = [
        'title' => 'array',
        'description' => 'array',
        'duration_minutes' => 'integer',
        'slot_step_minutes' => 'integer',
        'buffer_before_minutes' => 'integer',
        'buffer_after_minutes' => 'integer',
        'price' => 'decimal:2',
        'capacity' => 'integer',
        'min_booking_notice_hours' => 'integer',
        'max_booking_ahead_days' => 'integer',
        'cancellation_cutoff_hours' => 'integer',
        'custom_fields' => 'array',
        'requires_confirmation' => 'boolean',
        'is_active' => 'boolean',
    ];

    /**
     * @return HasMany<Appointment, $this>
     */
    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class, 'appointment_type_id');
    }

    public function getFormattedPriceAttribute(): ?string
    {
        if ($this->price === null) {
            return null;
        }

        return number_format((float) $this->price, 2).' '.$this->currency;
    }
}
