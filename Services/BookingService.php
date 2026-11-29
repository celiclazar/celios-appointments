<?php

namespace Modules\Appointments\Services;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Celios\Core\Models\User;
use Celios\Core\Services\ModuleManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Modules\Appointments\Events\AppointmentBooked;
use Modules\Appointments\Events\AppointmentCancelled;
use Modules\Appointments\Events\AppointmentConfirmed;
use Modules\Appointments\Events\AppointmentRescheduled;
use Modules\Appointments\Models\Appointment;
use Modules\Appointments\Models\AppointmentType;
use Modules\Appointments\Notifications\CustomerAppointmentNotification;
use Modules\Appointments\Notifications\HostAppointmentNotification;
use Modules\Crm\Models\Contact;

class BookingService
{
    public function __construct(
        protected AvailabilityService $availabilityService,
        protected CalendarSyncManager $calendarSyncManager
    ) {}

    /**
     * Create a new appointment booking.
     *
     * @param  array<string, mixed>  $data
     */
    public function createBooking(array $data): Appointment
    {
        $appTz = (string) config('app.timezone', 'UTC');
        $startAt = Carbon::parse($data['start_at'])->setTimezone($appTz);
        $hostUserId = isset($data['host_user_id']) && $data['host_user_id'] !== '' ? (int) $data['host_user_id'] : null;

        // Fetch external calendar busy intervals BEFORE acquiring DB locks (padded ±1 day for timezone safety)
        $externalBusyIntervals = $hostUserId
            ? $this->calendarSyncManager->getBusyIntervals(
                $hostUserId,
                $startAt->copy()->subDay(),
                $startAt->copy()->addDay()
            )
            : [];

        $appointment = DB::transaction(function () use ($data, $startAt, $hostUserId, $externalBusyIntervals, $appTz): Appointment {
            // Serialize concurrent bookings on the AppointmentType row
            $appointmentType = AppointmentType::whereKey($data['appointment_type_id'])
                ->lockForUpdate()
                ->firstOrFail();

            if (! $appointmentType->is_active) {
                throw new \InvalidArgumentException('Selected appointment type is not active.');
            }

            // Also serialize concurrent bookings across DIFFERENT AppointmentTypes for the same host
            if ($hostUserId) {
                User::whereKey($hostUserId)->lockForUpdate()->first();
            }

            $duration = max(1, (int) ($appointmentType->duration_minutes ?: config('appointments.default_duration', 30)));
            $endAt = isset($data['end_at'])
                ? Carbon::parse($data['end_at'])->setTimezone($appTz)
                : $startAt->copy()->addMinutes($duration);

            if ($endAt->lte($startAt)) {
                throw new \InvalidArgumentException('End time must be after start time.');
            }

            // Lock overlapping active bookings for this host (across ALL types) or type (when unassigned)
            $lockQueryStart = $startAt->copy()->subHours(12);
            $lockQueryEnd = $endAt->copy()->addHours(12);

            Appointment::query()
                ->when(
                    $hostUserId,
                    fn ($q) => $q->where('host_user_id', $hostUserId),
                    fn ($q) => $q->where('appointment_type_id', $appointmentType->id)
                )
                ->whereIn('status', [Appointment::STATUS_PENDING, Appointment::STATUS_CONFIRMED])
                ->where('start_at', '<', $lockQueryEnd)
                ->where('end_at', '>', $lockQueryStart)
                ->lockForUpdate()
                ->get(['id']);

            // Resolve the schedule date in the host/global schedule timezone
            $schedule = $this->availabilityService->resolveSchedule($hostUserId);
            $scheduleTz = $this->availabilityService->resolveTimezone($schedule);
            $scheduleDate = $startAt->copy()->setTimezone($scheduleTz);

            // Real-time availability check against schedule rules, group capacity, buffers, and external calendar
            $slots = $this->availabilityService->getSlotsForDate(
                $appointmentType,
                $scheduleDate,
                $hostUserId,
                $externalBusyIntervals
            );

            $isSlotAvailable = $slots->contains(function ($slot) use ($startAt, $endAt) {
                return $slot->is_available
                    && Carbon::parse($slot->start_at)->equalTo($startAt)
                    && Carbon::parse($slot->end_at)->equalTo($endAt);
            });

            if (! $isSlotAvailable) {
                throw new \InvalidArgumentException('Selected time slot is no longer available.');
            }

            $status = $appointmentType->requires_confirmation
                ? Appointment::STATUS_PENDING
                : Appointment::STATUS_CONFIRMED;

            return Appointment::create([
                'appointment_type_id' => $appointmentType->id,
                'host_user_id' => $hostUserId,
                'customer_user_id' => $data['customer_user_id'] ?? null,
                'customer_name' => $data['customer_name'],
                'customer_email' => strtolower(trim((string) $data['customer_email'])),
                'customer_phone' => $data['customer_phone'] ?? null,
                'start_at' => $startAt,
                'end_at' => $endAt,
                'status' => $status,
                'intake_data' => is_array($data['intake_data'] ?? null) ? $data['intake_data'] : [],
                'customer_notes' => $data['customer_notes'] ?? null,
                'admin_notes' => $data['admin_notes'] ?? null,
            ]);
        });

        // Sync with CRM module after transaction commits
        if (
            config('appointments.integrations.auto_sync_crm_lead')
            && class_exists(Contact::class)
            && (! class_exists(ModuleManager::class) || ModuleManager::isEnabled('crm'))
        ) {
            $this->syncWithCrm($appointment);
        }

        // Sync to staff Google Calendar after transaction commits
        if ($appointment->isConfirmed()) {
            $this->calendarSyncManager->syncAppointment($appointment);
        }

        AppointmentBooked::dispatch($appointment);
        $this->sendNotifications($appointment, 'booked');

        return $appointment;
    }

    /**
     * Confirm a pending appointment.
     */
    public function confirmBooking(Appointment $appointment, string $confirmedBy = 'admin'): Appointment
    {
        if (! $appointment->isPending()) {
            throw new \LogicException('Only pending appointments can be confirmed.');
        }

        $appointment->update([
            'status' => Appointment::STATUS_CONFIRMED,
        ]);

        $this->calendarSyncManager->syncAppointment($appointment);

        AppointmentConfirmed::dispatch($appointment, $confirmedBy);
        $this->sendNotifications($appointment, 'confirmed', notifyHost: false);

        return $appointment;
    }

    /**
     * Reschedule an existing appointment with full locking, availability, and cutoff enforcement.
     */
    public function rescheduleBooking(Appointment $appointment, Carbon $newStart, ?string $rescheduledBy = 'customer'): Appointment
    {
        $actor = $rescheduledBy ?: 'customer';

        if (! $appointment->canBeRescheduledBy($actor)) {
            throw new \LogicException('This appointment cannot be rescheduled due to cutoff policies.');
        }

        $appTz = (string) config('app.timezone', 'UTC');
        $normalizedNewStart = $newStart->copy()->setTimezone($appTz);
        $hostUserId = $appointment->host_user_id ? (int) $appointment->host_user_id : null;

        // Fetch external busy intervals BEFORE acquiring DB locks
        $externalBusyIntervals = $hostUserId
            ? $this->calendarSyncManager->getBusyIntervals(
                $hostUserId,
                $normalizedNewStart->copy()->subDay(),
                $normalizedNewStart->copy()->addDay()
            )
            : [];

        $previousStartAt = $appointment->start_at?->copy() ?? Carbon::now($appTz);

        $appointment = DB::transaction(function () use ($appointment, $normalizedNewStart, $hostUserId, $externalBusyIntervals, $actor): Appointment {
            /** @var Appointment $locked */
            $locked = Appointment::whereKey($appointment->id)->lockForUpdate()->firstOrFail();

            if (! $locked->canBeRescheduledBy($actor)) {
                throw new \LogicException('This appointment cannot be rescheduled due to cutoff policies.');
            }

            $appointmentType = AppointmentType::whereKey($locked->appointment_type_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($hostUserId) {
                User::whereKey($hostUserId)->lockForUpdate()->first();
            }

            $duration = max(1, (int) ($appointmentType->duration_minutes ?: config('appointments.default_duration', 30)));
            $normalizedNewEnd = $normalizedNewStart->copy()->addMinutes($duration);

            $schedule = $this->availabilityService->resolveSchedule($hostUserId);
            $scheduleTz = $this->availabilityService->resolveTimezone($schedule);
            $scheduleDate = $normalizedNewStart->copy()->setTimezone($scheduleTz);

            // Check availability excluding the appointment being rescheduled
            $slots = $this->availabilityService->getSlotsForDate(
                $appointmentType,
                $scheduleDate,
                $hostUserId,
                $externalBusyIntervals,
                excludeAppointmentId: $locked->id
            );

            $isSlotAvailable = $slots->contains(function ($slot) use ($normalizedNewStart, $normalizedNewEnd) {
                return $slot->is_available
                    && Carbon::parse($slot->start_at)->equalTo($normalizedNewStart)
                    && Carbon::parse($slot->end_at)->equalTo($normalizedNewEnd);
            });

            if (! $isSlotAvailable) {
                throw new \InvalidArgumentException('Selected time slot is no longer available.');
            }

            // Preserve current status (do not silently auto-confirm a pending appointment)
            $locked->update([
                'start_at' => $normalizedNewStart,
                'end_at' => $normalizedNewEnd,
            ]);

            return $locked;
        });

        if ($appointment->isConfirmed()) {
            $this->calendarSyncManager->updateAppointment($appointment);
        }

        AppointmentRescheduled::dispatch($appointment, $previousStartAt, $actor);
        $this->sendNotifications($appointment, 'rescheduled', previousStartAt: $previousStartAt);

        return $appointment;
    }

    /**
     * Cancel an appointment.
     * Customers obey cancellation_cutoff_hours; admins and hosts may cancel at any time.
     */
    public function cancelBooking(Appointment $appointment, ?string $reason = null, string $cancelledBy = 'customer'): bool
    {
        if (! $appointment->canBeCancelledBy($cancelledBy)) {
            throw new \LogicException('This appointment cannot be cancelled due to cutoff policies.');
        }

        $appointment->update([
            'status' => Appointment::STATUS_CANCELLED,
            'cancellation_reason' => $reason,
            'cancelled_at' => Carbon::now(),
            'cancelled_by' => $cancelledBy,
        ]);

        $this->calendarSyncManager->removeAppointment($appointment);

        AppointmentCancelled::dispatch($appointment, $reason, $cancelledBy);
        $this->sendNotifications($appointment, 'cancelled');

        return true;
    }

    /**
     * Create or non-destructively touch CRM contact (never overwrites existing name, phone, or source).
     */
    protected function syncWithCrm(Appointment $appointment): void
    {
        try {
            $email = strtolower(trim((string) $appointment->customer_email));
            if ($email === '') {
                return;
            }

            $existing = Contact::where('email', $email)->first();

            if ($existing) {
                $updates = ['last_contacted_at' => Carbon::now()];
                if (blank($existing->phone) && filled($appointment->customer_phone)) {
                    $updates['phone'] = $appointment->customer_phone;
                }
                $existing->update($updates);

                return;
            }

            Contact::create([
                'name' => $appointment->customer_name,
                'email' => $email,
                'phone' => $appointment->customer_phone,
                'stage' => 'lead',
                'source' => 'appointment_booking',
                'last_contacted_at' => Carbon::now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Appointments: CRM sync skipped', ['error' => $e->getMessage()]);
        }
    }

    protected function sendNotifications(
        Appointment $appointment,
        string $eventType,
        ?CarbonInterface $previousStartAt = null,
        bool $notifyCustomer = true,
        bool $notifyHost = true
    ): void {
        if (! config('appointments.notifications.enabled', true)) {
            return;
        }

        if ($notifyCustomer && config('appointments.notifications.notify_customer', true) && filled($appointment->customer_email)) {
            try {
                Notification::route('mail', $appointment->customer_email)
                    ->notify(new CustomerAppointmentNotification($appointment, $eventType, $previousStartAt));
            } catch (\Throwable $e) {
                Log::warning('Appointments: Failed sending customer notification', [
                    'appointment_id' => $appointment->id,
                    'event' => $eventType,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if ($notifyHost && config('appointments.notifications.notify_host', true) && $appointment->hostUser) {
            try {
                $appointment->hostUser->notify(
                    new HostAppointmentNotification($appointment, $eventType, $previousStartAt)
                );
            } catch (\Throwable $e) {
                Log::warning('Appointments: Failed sending host notification', [
                    'appointment_id' => $appointment->id,
                    'event' => $eventType,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }
}
