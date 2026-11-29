<?php

namespace Modules\Appointments\Services;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Celios\Core\Models\User;
use Illuminate\Support\Collection;
use Modules\Appointments\DTO\SlotData;
use Modules\Appointments\Models\Appointment;
use Modules\Appointments\Models\AppointmentSchedule;
use Modules\Appointments\Models\AppointmentType;

class AvailabilityService
{
    /**
     * Resolve active schedule for a specific host, falling back to global default schedule.
     */
    public function resolveSchedule(?int $hostUserId = null): ?AppointmentSchedule
    {
        if ($hostUserId) {
            $schedule = AppointmentSchedule::where('user_id', $hostUserId)
                ->where('is_active', true)
                ->first();

            if ($schedule) {
                return $schedule;
            }
        }

        return AppointmentSchedule::whereNull('user_id')
            ->where('is_active', true)
            ->first();
    }

    /**
     * Resolve effective IANA timezone for a schedule.
     */
    public function resolveTimezone(?AppointmentSchedule $schedule = null): string
    {
        if ($schedule) {
            return $schedule->getEffectiveTimezone();
        }

        $appTz = (string) config('app.timezone', 'UTC');

        return in_array($appTz, timezone_identifiers_list(), true) ? $appTz : 'UTC';
    }

    /**
     * Determine whether a user is an active, eligible host for public bookings.
     */
    public function isHostEligible(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }

        $user = User::query()->find($userId);
        if (! $user || ! $user->status) {
            return false;
        }

        if (AppointmentSchedule::where('user_id', $userId)->where('is_active', true)->exists()) {
            return true;
        }

        return method_exists($user, 'hasAnyRole')
            && $user->hasAnyRole(['super_admin', 'super-admin', 'admin', 'panel_user']);
    }

    /**
     * List active staff/hosts eligible for public booking selection.
     *
     * @return Collection<int, array{id: int, name: string}>
     */
    public function getEligibleHosts(): Collection
    {
        $scheduledUserIds = AppointmentSchedule::query()
            ->whereNotNull('user_id')
            ->where('is_active', true)
            ->pluck('user_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $query = User::query()
            ->where(function ($q) {
                $q->where('status', 'active')
                    ->orWhere('status', '1')
                    ->orWhere('status', 1);
            })
            ->where(function ($q) use ($scheduledUserIds) {
                if (! empty($scheduledUserIds)) {
                    $q->whereIn('id', $scheduledUserIds);
                }

                $q->orWhereHas('roles', function ($rq) {
                    $rq->whereIn('name', ['super_admin', 'super-admin', 'admin', 'panel_user']);
                });
            })
            ->orderBy('name');

        return $query->get(['id', 'name'])
            ->map(fn (User $u) => [
                'id' => (int) $u->id,
                'name' => (string) $u->name,
            ])
            ->values();
    }

    /**
     * Get all calculated slots for a given appointment type and date.
     *
     * @param  array<int, array{start: string, end: string}>  $externalBusyIntervals
     * @return Collection<int, SlotData>
     */
    public function getSlotsForDate(
        AppointmentType $appointmentType,
        CarbonInterface $date,
        ?int $hostUserId = null,
        array $externalBusyIntervals = [],
        ?int $excludeAppointmentId = null
    ): Collection {
        if (! $appointmentType->is_active) {
            return collect();
        }

        // 1. Resolve schedule and timezone
        $schedule = $this->resolveSchedule($hostUserId);
        $timezone = $this->resolveTimezone($schedule);

        // Interpret the requested calendar date in the schedule's timezone
        $scheduleDate = Carbon::createFromFormat('Y-m-d', $date->format('Y-m-d'), $timezone)->startOfDay();
        $now = Carbon::now($timezone);

        // 2. Min notice & Max advance booking checks
        $minNotice = max(0, (int) ($appointmentType->min_booking_notice_hours ?? 0));
        $maxAhead = max(1, (int) ($appointmentType->max_booking_ahead_days ?: config('appointments.max_booking_ahead_days', 60)));

        $minAllowedStart = $now->copy()->addHours($minNotice);
        $maxAllowedDate = $now->copy()->addDays($maxAhead)->endOfDay();

        if ($scheduleDate->gt($maxAllowedDate) || $scheduleDate->copy()->endOfDay()->lt($minAllowedStart)) {
            return collect();
        }

        // 3. Resolve working periods for the date (checking date-specific overrides)
        $workingPeriods = $this->resolveWorkingPeriodsForDate($schedule, $scheduleDate);

        if (empty($workingPeriods)) {
            return collect();
        }

        // 4. Fetch existing active bookings overlapping this schedule day (with buffer padding)
        $existingBookings = $this->getExistingBookingsForDate(
            $appointmentType,
            $scheduleDate,
            $hostUserId,
            $excludeAppointmentId
        );

        // Parse external busy intervals once
        $parsedExternalBusy = [];
        foreach ($externalBusyIntervals as $busy) {
            if (empty($busy['start']) || empty($busy['end'])) {
                continue;
            }
            try {
                $bStart = Carbon::parse($busy['start']);
                $bEnd = Carbon::parse($busy['end']);
                if ($bEnd->gt($bStart)) {
                    $parsedExternalBusy[] = [$bStart, $bEnd];
                }
            } catch (\Throwable) {
                continue;
            }
        }

        // 5. Generate discrete candidate slots (strict positive bounds prevent infinite loops)
        $slots = collect();
        $duration = max(1, (int) ($appointmentType->duration_minutes ?: config('appointments.default_duration', 30)));
        $step = max(1, (int) ($appointmentType->slot_step_minutes ?: $duration));
        $bufferBefore = max(0, (int) ($appointmentType->buffer_before_minutes ?? 0));
        $bufferAfter = max(0, (int) ($appointmentType->buffer_after_minutes ?? 0));
        $capacity = max(1, (int) ($appointmentType->capacity ?: 1));

        foreach ($workingPeriods as $period) {
            if (empty($period['start']) || empty($period['end'])) {
                continue;
            }

            try {
                $periodStart = Carbon::parse($scheduleDate->format('Y-m-d').' '.$period['start'], $timezone);
                $periodEnd = Carbon::parse($scheduleDate->format('Y-m-d').' '.$period['end'], $timezone);
            } catch (\Throwable) {
                continue;
            }

            if ($periodEnd->lte($periodStart)) {
                continue;
            }

            $cursor = $periodStart->copy();

            while ($cursor->copy()->addMinutes($duration)->lte($periodEnd)) {
                $slotStart = $cursor->copy();
                $slotEnd = $cursor->copy()->addMinutes($duration);

                // Slot with its buffers
                $slotWindowStart = $slotStart->copy()->subMinutes($bufferBefore);
                $slotWindowEnd = $slotEnd->copy()->addMinutes($bufferAfter);

                // Check min notice
                if ($slotStart->lt($minAllowedStart)) {
                    $cursor->addMinutes($step);

                    continue;
                }

                // Check conflicts with existing bookings (handling group capacity accurately)
                $sameSlotCount = 0;
                $hasHardConflict = false;

                foreach ($existingBookings as $booking) {
                    if (! $booking->start_at || ! $booking->end_at) {
                        continue;
                    }

                    // Group session: only share the exact same slot of the same appointment type
                    if (
                        $capacity > 1
                        && (int) $booking->appointment_type_id === (int) $appointmentType->id
                        && $booking->start_at->equalTo($slotStart)
                        && $booking->end_at->equalTo($slotEnd)
                    ) {
                        $sameSlotCount++;

                        continue;
                    }

                    $bType = $booking->appointmentType;
                    $bBufferBefore = max(0, (int) ($bType->buffer_before_minutes ?? 0));
                    $bBufferAfter = max(0, (int) ($bType->buffer_after_minutes ?? 0));

                    $bWindowStart = $booking->start_at->copy()->subMinutes($bBufferBefore);
                    $bWindowEnd = $booking->end_at->copy()->addMinutes($bBufferAfter);

                    // Overlap formula: startA < endB && endA > startB
                    if ($slotWindowStart->lt($bWindowEnd) && $slotWindowEnd->gt($bWindowStart)) {
                        $hasHardConflict = true;
                        break;
                    }
                }

                $isAvailable = ! $hasHardConflict && $sameSlotCount < $capacity;

                // Check external calendar busy blocks (Google Calendar Free/Busy)
                if ($isAvailable && ! empty($parsedExternalBusy)) {
                    foreach ($parsedExternalBusy as [$busyStart, $busyEnd]) {
                        if ($slotWindowStart->lt($busyEnd) && $slotWindowEnd->gt($busyStart)) {
                            $isAvailable = false;
                            break;
                        }
                    }
                }

                if ($isAvailable) {
                    $slots->push(SlotData::make($slotStart, $slotEnd, true));
                }

                $cursor->addMinutes($step);
            }
        }

        return $slots;
    }

    /**
     * Resolve working periods for a given date, respecting date overrides and holidays.
     * When a schedule exists, an empty period list for a weekday means that day is explicitly OFF
     * (never falls back to global default_working_hours).
     *
     * @return array<int, array{start: string, end: string}>
     */
    protected function resolveWorkingPeriodsForDate(?AppointmentSchedule $schedule, Carbon $date): array
    {
        $dateStr = $date->format('Y-m-d');
        $dayOfWeek = $date->dayOfWeek; // 0 = Sunday, 1 = Monday ... 6 = Saturday

        if ($schedule) {
            // Check specific override for this date
            $override = $schedule->overrides()->whereDate('date', $dateStr)->first();

            if ($override) {
                if ($override->is_unavailable) {
                    return []; // Full day off / holiday
                }

                if (! empty($override->custom_periods) && is_array($override->custom_periods)) {
                    return $override->custom_periods;
                }
            }

            // Normal weekly periods — if empty, this weekday is intentionally a day off
            $periods = $schedule->periods()->where('day_of_week', $dayOfWeek)->get();

            return $periods->map(fn ($p) => [
                'start' => substr((string) $p->start_time, 0, 5),
                'end' => substr((string) $p->end_time, 0, 5),
            ])->all();
        }

        // Fallback to default working hours in config ONLY when no schedule exists
        $defaults = config("appointments.default_working_hours.{$dayOfWeek}");
        if (is_array($defaults) && ! empty($defaults['start']) && ! empty($defaults['end'])) {
            return [$defaults];
        }

        return [];
    }

    /**
     * Get existing confirmed or pending bookings overlapping the given schedule day (with buffer padding).
     *
     * @return Collection<int, Appointment>
     */
    protected function getExistingBookingsForDate(
        AppointmentType $type,
        Carbon $scheduleDate,
        ?int $hostUserId = null,
        ?int $excludeAppointmentId = null
    ): Collection {
        $appTz = (string) config('app.timezone', 'UTC');

        // Convert schedule day boundaries to app timezone with 12h padding to catch multi-day bookings and midnight-straddling buffers
        $queryStart = $scheduleDate->copy()->startOfDay()->setTimezone($appTz)->subHours(12);
        $queryEnd = $scheduleDate->copy()->endOfDay()->setTimezone($appTz)->addHours(12);

        $query = Appointment::with('appointmentType')
            ->whereIn('status', [Appointment::STATUS_CONFIRMED, Appointment::STATUS_PENDING])
            ->where('start_at', '<', $queryEnd)
            ->where('end_at', '>', $queryStart)
            ->when($excludeAppointmentId !== null, fn ($q) => $q->where('id', '!=', $excludeAppointmentId));

        if ($hostUserId) {
            $query->where('host_user_id', $hostUserId);
        } else {
            $query->where('appointment_type_id', $type->id);
        }

        return $query->get();
    }
}
