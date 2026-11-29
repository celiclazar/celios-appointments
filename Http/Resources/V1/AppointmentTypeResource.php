<?php

namespace Modules\Appointments\Http\Resources\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Appointments\Models\AppointmentType;

/**
 * @mixin AppointmentType
 */
class AppointmentTypeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'title' => $this->displayTitle(),
            'description' => $this->getTranslation('description', app()->getLocale(), true),
            'duration_minutes' => $this->duration_minutes,
            'slot_step_minutes' => $this->slot_step_minutes,
            'buffer_before_minutes' => $this->buffer_before_minutes,
            'buffer_after_minutes' => $this->buffer_after_minutes,
            'color' => $this->color,
            'price' => $this->price !== null ? (float) $this->price : null,
            'currency' => $this->currency,
            'formatted_price' => $this->formatted_price,
            'capacity' => $this->capacity,
            'location_type' => $this->location_type,
            'location_details' => $this->location_details,
            'min_booking_notice_hours' => $this->min_booking_notice_hours,
            'max_booking_ahead_days' => $this->max_booking_ahead_days,
            'cancellation_cutoff_hours' => $this->cancellation_cutoff_hours,
            'requires_confirmation' => (bool) $this->requires_confirmation,
            'is_active' => (bool) $this->is_active,
            'custom_fields' => collect($this->custom_fields ?? [])->map(function ($field) {
                if (! is_array($field)) {
                    return null;
                }

                return [
                    'key' => $field['key'] ?? '',
                    'label' => $field['label'] ?? '',
                    'type' => $field['type'] ?? 'text',
                    'is_required' => (bool) ($field['is_required'] ?? false),
                    'options' => AppointmentType::parseFieldOptions($field),
                ];
            })->filter()->values()->all(),
        ];
    }
}
