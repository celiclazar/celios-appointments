<?php

namespace Modules\Appointments\Http\Resources\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Appointments\Models\Appointment;

/**
 * @mixin Appointment
 */
class AppointmentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'reference_code' => $this->reference_code,
            'appointment_type_id' => $this->appointment_type_id,
            'appointment_type' => $this->whenLoaded('appointmentType', fn () => $this->appointmentType ? [
                'id' => $this->appointmentType->id,
                'slug' => $this->appointmentType->slug,
                'title' => $this->appointmentType->displayTitle(),
                'duration_minutes' => $this->appointmentType->duration_minutes,
                'color' => $this->appointmentType->color,
                'location_type' => $this->appointmentType->location_type,
                'location_details' => $this->appointmentType->location_details,
            ] : null),
            'host_user_id' => $this->host_user_id,
            'host_user' => $this->whenLoaded('hostUser', fn () => $this->hostUser ? [
                'id' => $this->hostUser->id,
                'name' => $this->hostUser->name,
            ] : null),
            'customer_user_id' => $this->customer_user_id,
            'customer_name' => $this->customer_name,
            'customer_email' => $this->customer_email,
            'customer_phone' => $this->customer_phone,
            'start_at' => $this->start_at?->toIso8601String(),
            'end_at' => $this->end_at?->toIso8601String(),
            'status' => $this->status,
            'meeting_url' => $this->meeting_url,
            'customer_notes' => $this->customer_notes,
            'intake_data' => $this->intake_data ?? [],
            'cancellation_reason' => $this->cancellation_reason,
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancelled_by' => $this->cancelled_by,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
