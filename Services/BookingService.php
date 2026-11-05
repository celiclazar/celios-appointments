<?php

namespace Modules\Appointments\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Appointments\Models\Appointment;
use Modules\Appointments\Models\AppointmentType;

class BookingService
{
    public function __construct(
        protected AvailabilityService $availabilityService,
        protected CalendarSyncManager $calendarSyncManager
    ) {}

    /**
     * Create a new appointment booking.
     */
    public function createBooking(array $data): Appointment
    {
        return DB::transaction(function () use ($data) {
            $appointmentType = AppointmentType::findOrFail($data['appointment_type_id']);
            $startAt = Carbon::parse($data['start_at']);
            $duration = $appointmentType->duration_minutes ?: 30;
            $endAt = isset($data['end_at']) ? Carbon::parse($data['end_at']) : $startAt->copy()->addMinutes($duration);
            $hostUserId = $data['host_user_id'] ?? null;

            // 1. Double check availability in real time
            $slots = $this->availabilityService->getSlotsForDate(
                $appointmentType,
                $startAt,
                $hostUserId,
                $hostUserId ? $this->calendarSyncManager->getBusyIntervals($hostUserId, $startAt->copy()->startOfDay(), $startAt->copy()->endOfDay()) : []
            );

            $isSlotAvailable = $slots->contains(function ($slot) use ($startAt) {
                return Carbon::parse($slot->start_at)->equalTo($startAt) && $slot->is_available;
            });

            if (! $isSlotAvailable) {
                throw new \InvalidArgumentException('Selected time slot is no longer available.');
            }

            // 2. Determine initial status
            $status = $appointmentType->requires_confirmation
                ? Appointment::STATUS_PENDING
                : Appointment::STATUS_CONFIRMED;

            // 3. Create appointment
            $appointment = Appointment::create([
                'appointment_type_id' => $appointmentType->id,
                'host_user_id' => $hostUserId,
                'customer_user_id' => $data['customer_user_id'] ?? null,
                'customer_name' => $data['customer_name'],
                'customer_email' => $data['customer_email'],
                'customer_phone' => $data['customer_phone'] ?? null,
                'start_at' => $startAt,
                'end_at' => $endAt,
                'status' => $status,
                'intake_data' => $data['intake_data'] ?? [],
                'customer_notes' => $data['customer_notes'] ?? null,
                'admin_notes' => $data['admin_notes'] ?? null,
            ]);

            // 4. Sync with CRM module if enabled
            if (config('appointments.integrations.auto_sync_crm_lead') && class_exists(\Modules\Crm\Models\Contact::class)) {
                $this->syncWithCrm($appointment);
            }

            // 5. Sync to staff Google Calendar if confirmed
            if ($appointment->isConfirmed()) {
                $this->calendarSyncManager->syncAppointment($appointment);
            }

            return $appointment;
        });
    }

    /**
     * Reschedule an existing appointment.
     */
    public function rescheduleBooking(Appointment $appointment, Carbon $newStart, ?string $rescheduledBy = 'customer'): Appointment
    {
        if (! $appointment->canBeRescheduled()) {
            throw new \LogicException('This appointment cannot be rescheduled due to cutoff policies.');
        }

        $duration = $appointment->appointmentType?->duration_minutes ?: 30;
        $newEnd = $newStart->copy()->addMinutes($duration);

        $appointment->update([
            'start_at' => $newStart,
            'end_at' => $newEnd,
            'status' => Appointment::STATUS_CONFIRMED,
        ]);

        $this->calendarSyncManager->updateAppointment($appointment);

        return $appointment;
    }

    /**
     * Cancel an appointment.
     */
    public function cancelBooking(Appointment $appointment, ?string $reason = null, string $cancelledBy = 'customer'): bool
    {
        if (! $appointment->canBeCancelled()) {
            throw new \LogicException('This appointment cannot be cancelled due to cutoff policies.');
        }

        $appointment->update([
            'status' => Appointment::STATUS_CANCELLED,
            'cancellation_reason' => $reason,
            'cancelled_at' => Carbon::now(),
            'cancelled_by' => $cancelledBy,
        ]);

        $this->calendarSyncManager->removeAppointment($appointment);

        return true;
    }

    /**
     * Create or update CRM contact.
     */
    protected function syncWithCrm(Appointment $appointment): void
    {
        try {
            \Modules\Crm\Models\Contact::updateOrCreate(
                ['email' => $appointment->customer_email],
                [
                    'name' => $appointment->customer_name,
                    'phone' => $appointment->customer_phone,
                    'source' => 'appointment_booking',
                    'last_contacted_at' => Carbon::now(),
                ]
            );
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Appointments: CRM sync skipped', ['error' => $e->getMessage()]);
        }
    }
}
