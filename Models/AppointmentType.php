<?php

namespace Modules\Appointments\Models;

use Celios\Core\Traits\HasLocalizedDisplay;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\Translatable\HasTranslations;

class AppointmentType extends Model
{
    use HasFactory, HasLocalizedDisplay, HasTranslations, LogsActivity;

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

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly([
                'slug',
                'duration_minutes',
                'slot_step_minutes',
                'price',
                'currency',
                'capacity',
                'location_type',
                'requires_confirmation',
                'is_active',
            ])
            ->logOnlyDirty()
            ->useLogName('Appointments')
            ->setDescriptionForEvent(fn (string $eventName) => "Appointment type {$this->slug} was {$eventName}");
    }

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

    /**
     * Parse options defined on a select custom field into a clean string list.
     *
     * @param  array<string, mixed>  $field
     * @return array<int, string>
     */
    public static function parseFieldOptions(array $field): array
    {
        $raw = $field['options'] ?? [];

        if (is_string($raw)) {
            $lines = preg_split('/\r\n|\r|\n/', $raw) ?: [];

            return array_values(array_filter(array_map('trim', $lines), fn (string $opt) => $opt !== ''));
        }

        if (is_array($raw)) {
            return array_values(array_filter(
                array_map(fn ($opt) => is_scalar($opt) ? trim((string) $opt) : '', $raw),
                fn (string $opt) => $opt !== ''
            ));
        }

        return [];
    }

    /**
     * Validate and whitelist customer intake_data strictly against configured custom_fields.
     *
     * @param  array<string, mixed>  $rawInput
     * @return array<string, scalar|null>
     *
     * @throws ValidationException
     */
    public function validateAndFilterIntakeData(array $rawInput): array
    {
        $definedFields = is_array($this->custom_fields) ? $this->custom_fields : [];

        if (empty($definedFields)) {
            return [];
        }

        $clean = [];
        $errors = [];

        foreach ($definedFields as $field) {
            if (! is_array($field)) {
                continue;
            }

            $key = isset($field['key']) && is_string($field['key']) ? trim($field['key']) : '';
            if ($key === '') {
                continue;
            }

            $label = isset($field['label']) && is_string($field['label']) && $field['label'] !== ''
                ? $field['label']
                : $key;
            $type = isset($field['type']) && is_string($field['type']) ? $field['type'] : 'text';
            $required = (bool) ($field['is_required'] ?? false);
            $hasValue = array_key_exists($key, $rawInput);
            $value = $hasValue ? $rawInput[$key] : null;

            if ($type === 'checkbox') {
                $boolVal = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($required && $boolVal !== true) {
                    $errors["intake_data.{$key}"] = [__('validation.accepted', ['attribute' => $label])];

                    continue;
                }

                if ($hasValue) {
                    $clean[$key] = (bool) $boolVal;
                }

                continue;
            }

            if ($value !== null && ! is_scalar($value)) {
                $errors["intake_data.{$key}"] = [__('validation.string', ['attribute' => $label])];

                continue;
            }

            $strVal = $value !== null ? trim((string) $value) : '';

            if ($required && $strVal === '') {
                $errors["intake_data.{$key}"] = [__('validation.required', ['attribute' => $label])];

                continue;
            }

            if ($strVal === '') {
                continue;
            }

            $maxLen = $type === 'textarea' ? 5000 : 500;
            if (mb_strlen($strVal) > $maxLen) {
                $errors["intake_data.{$key}"] = [__('validation.max.string', ['attribute' => $label, 'max' => $maxLen])];

                continue;
            }

            if ($type === 'select') {
                $options = self::parseFieldOptions($field);
                if (! empty($options) && ! in_array($strVal, $options, true)) {
                    $errors["intake_data.{$key}"] = [__('validation.in', ['attribute' => $label])];

                    continue;
                }
            }

            $clean[$key] = $strVal;
        }

        if (! empty($errors)) {
            throw ValidationException::withMessages($errors);
        }

        return $clean;
    }
}
