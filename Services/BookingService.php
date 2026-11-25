<?php

namespace Modules\Appointments\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Appointments\Models\Appointment;
use Modules\Appointments\Models\AppointmentType;
use Modules\Crm\Models\Contact;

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
        $startAt = Carbon::parse($data['start_at']);
        $hostUserId = $data['host_user_id'] ?? null;

        // Fetch external calendar busy intervals BEFORE acquiring DB locks
        $externalBusyIntervals = $hostUserId
            ? $this->calendarSyncManager->getBusyIntervals(
                (int) $hostUserId,
                $startAt->copy()->startOfDay(),
                $startAt->copy()->endOfDay()
            )
            : [];

        $appointment = DB::transaction(function () use ($data, $startAt, $hostUserId, $externalBusyIntervals): Appointment {
            // Serialize concurrent bookings on the same AppointmentType row
            $appointmentType = AppointmentType::whereKey($data['appointment_type_id'])
                ->lockForUpdate()
                ->firstOrFail();

            $duration = $appointmentType->duration_minutes ?: 30;
            $endAt = isset($data['end_at']) ? Carbon::parse($data['end_at']) : $startAt->copy()->addMinutes($duration);

            // Lock overlapping bookings to prevent double-booking race conditions
            $bufferBefore = (int) ($appointmentType->buffer_before_minutes ?? 0);
            $bufferAfter = (int) ($appointmentType->buffer_after_minutes ?? 0);
            $windowStart = $startAt->copy()->subMinutes($bufferBefore);
            $windowEnd = $endAt->copy()->addMinutes($bufferAfter);

            $overlappingCount = Appointment::query()
                ->where('appointment_type_id', $appointmentType->id)
                ->when($hostUserId, fn ($q) => $q->where('host_user_id', $hostUserId))
                ->whereIn('status', [Appointment::STATUS_PENDING, Appointment::STATUS_CONFIRMED])
                ->where('start_at', '<', $windowEnd)
                ->where('end_at', '>', $windowStart)
                ->lockForUpdate()
                ->count();

            $capacity = max(1, (int) ($appointmentType->capacity ?? 1));
            if ($overlappingCount >= $capacity) {
                throw new \InvalidArgumentException('Selected time slot is no longer available.');
            }

            // 1. Double check availability in real time against schedule rules + external calendar
            $slots = $this->availabilityService->getSlotsForDate(
                $appointmentType,
                $startAt,
                $hostUserId,
                $externalBusyIntervals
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
            return Appointment::create([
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
        });

        // 4. Sync with CRM module after transaction commits
        if (config('appointments.integrations.auto_sync_crm_lead') && class_exists(Contact::class)) {
            $this->syncWithCrm($appointment);
        }

        // 5. Sync to staff Google Calendar after transaction commits
        if ($appointment->isConfirmed()) {
            $this->calendarSyncManager->syncAppointment($appointment);
        }

        return $appointment;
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
            Contact::updateOrCreate(
                ['email' => $appointment->customer_email],
                [
                    'name' => $appointment->customer_name,
                    'phone' => $appointment->customer_phone,
                    'source' => 'appointment_booking',
                    'last_contacted_at' => Carbon::now(),
                ]
            );
        } catch (\Throwable $e) {
            Log::warning('Appointments: CRM sync skipped', ['error' => $e->getMessage()]);
        }
    }
}
