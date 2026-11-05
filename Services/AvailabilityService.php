<?php

namespace Modules\Appointments\Services;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Modules\Appointments\DTO\SlotData;
use Modules\Appointments\Models\Appointment;
use Modules\Appointments\Models\AppointmentSchedule;
use Modules\Appointments\Models\AppointmentType;

class AvailabilityService
{
    /**
     * Get all calculated slots for a given appointment type and date.
     *
     * @return Collection<int, SlotData>
     */
    public function getSlotsForDate(
        AppointmentType $appointmentType,
        CarbonInterface $date,
        ?int $hostUserId = null,
        array $externalBusyIntervals = []
    ): Collection {
        $date = Carbon::parse($date)->startOfDay();
        $now = Carbon::now();

        // 1. Min notice & Max advance booking checks
        $minNotice = $appointmentType->min_booking_notice_hours ?? 0;
        $maxAhead = $appointmentType->max_booking_ahead_days ?: 60;

        $minAllowedStart = $now->copy()->addHours($minNotice);
        $maxAllowedDate = $now->copy()->addDays($maxAhead)->endOfDay();

        if ($date->gt($maxAllowedDate) || $date->endOfDay()->lt($minAllowedStart)) {
            return collect();
        }

        // 2. Resolve schedule
        $schedule = null;
        if ($hostUserId) {
            $schedule = AppointmentSchedule::where('user_id', $hostUserId)->where('is_active', true)->first();
        }

        if (! $schedule) {
            $schedule = AppointmentSchedule::whereNull('user_id')->where('is_active', true)->first();
        }

        // 3. Resolve working periods for the date (checking date-specific overrides)
        $workingPeriods = $this->resolveWorkingPeriodsForDate($schedule, $date);

        if (empty($workingPeriods)) {
            return collect();
        }

        // 4. Fetch existing active bookings for this date and host/type
        $existingBookings = $this->getExistingBookingsForDate($appointmentType, $date, $hostUserId);

        // 5. Generate discrete candidate slots
        $slots = collect();
        $duration = $appointmentType->duration_minutes ?: 30;
        $step = $appointmentType->slot_step_minutes ?: $duration;
        $bufferBefore = $appointmentType->buffer_before_minutes ?: 0;
        $bufferAfter = $appointmentType->buffer_after_minutes ?: 0;

        foreach ($workingPeriods as $period) {
            $periodStart = Carbon::parse($date->format('Y-m-d') . ' ' . $period['start']);
            $periodEnd = Carbon::parse($date->format('Y-m-d') . ' ' . $period['end']);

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

                // Check conflict with existing appointments
                $conflictCount = 0;
                foreach ($existingBookings as $booking) {
                    $bType = $booking->appointmentType;
                    $bBufferBefore = $bType?->buffer_before_minutes ?: 0;
                    $bBufferAfter = $bType?->buffer_after_minutes ?: 0;

                    $bWindowStart = $booking->start_at->copy()->subMinutes($bBufferBefore);
                    $bWindowEnd = $booking->end_at->copy()->addMinutes($bBufferAfter);

                    // Overlap formula: startA < endB && endA > startB
                    if ($slotWindowStart->lt($bWindowEnd) && $slotWindowEnd->gt($bWindowStart)) {
                        $conflictCount++;
                    }
                }

                $isAvailable = $conflictCount < ($appointmentType->capacity ?: 1);

                // Check external calendar busy blocks (Google Calendar Free/Busy)
                if ($isAvailable && ! empty($externalBusyIntervals)) {
                    foreach ($externalBusyIntervals as $busy) {
                        $busyStart = Carbon::parse($busy['start']);
                        $busyEnd = Carbon::parse($busy['end']);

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

                if (! empty($override->custom_periods)) {
                    return $override->custom_periods;
                }
            }

            // Normal weekly periods
            $periods = $schedule->periods()->where('day_of_week', $dayOfWeek)->get();

            if ($periods->isNotEmpty()) {
                return $periods->map(fn ($p) => [
                    'start' => substr($p->start_time, 0, 5),
                    'end' => substr($p->end_time, 0, 5),
                ])->all();
            }
        }

        // Fallback to default working hours in config
        $defaults = config("appointments.default_working_hours.{$dayOfWeek}");
        if ($defaults) {
            return [$defaults];
        }

        return [];
    }

    /**
     * Get existing confirmed or pending bookings for date.
     */
    protected function getExistingBookingsForDate(AppointmentType $type, Carbon $date, ?int $hostUserId = null): Collection
    {
        $dayStart = $date->copy()->startOfDay();
        $dayEnd = $date->copy()->endOfDay();

        $query = Appointment::with('appointmentType')
            ->whereIn('status', [Appointment::STATUS_CONFIRMED, Appointment::STATUS_PENDING])
            ->where(function ($q) use ($dayStart, $dayEnd) {
                $q->whereBetween('start_at', [$dayStart, $dayEnd])
                  ->orWhereBetween('end_at', [$dayStart, $dayEnd]);
            });

        if ($hostUserId) {
            $query->where('host_user_id', $hostUserId);
        } else {
            $query->where('appointment_type_id', $type->id);
        }

        return $query->get();
    }
}
