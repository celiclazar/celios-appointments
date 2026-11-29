<?php

namespace Modules\Appointments\Services;

use Carbon\Carbon;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Log;
use Modules\Appointments\Contracts\CalendarDriverInterface;
use Modules\Appointments\Drivers\GoogleCalendarDriver;
use Modules\Appointments\Drivers\IcsDriver;
use Modules\Appointments\Models\Appointment;

class CalendarSyncManager
{
    protected Application $app;

    /** @var array<string, CalendarDriverInterface> */
    protected array $drivers = [];

    public function __construct(Application $app)
    {
        $this->app = $app;
    }

    public function driver(?string $name = null): CalendarDriverInterface
    {
        $name = $name ?: (string) config('appointments.calendar.default_driver', 'google');

        if (! isset($this->drivers[$name])) {
            $this->drivers[$name] = $this->createDriver($name);
        }

        return $this->drivers[$name];
    }

    public function ics(): IcsDriver
    {
        return $this->app->make(IcsDriver::class);
    }

    protected function createDriver(string $name): CalendarDriverInterface
    {
        return match ($name) {
            'google' => $this->app->make(GoogleCalendarDriver::class),
            default => throw new \InvalidArgumentException("Unsupported calendar driver [{$name}]"),
        };
    }

    /**
     * Push appointment to staff's connected calendar (or update if already synced).
     */
    public function syncAppointment(Appointment $appointment): void
    {
        if (! $appointment->host_user_id) {
            return;
        }

        if ($appointment->external_event_id) {
            $this->updateAppointment($appointment);

            return;
        }

        try {
            $this->driver()->createEvent($appointment);
        } catch (\Throwable $e) {
            Log::warning('CalendarSyncManager: Failed to sync appointment', [
                'appointment_id' => $appointment->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Update appointment on staff's connected calendar (or create if not yet synced).
     */
    public function updateAppointment(Appointment $appointment): void
    {
        if (! $appointment->host_user_id) {
            return;
        }

        if (! $appointment->external_event_id) {
            $this->syncAppointment($appointment);

            return;
        }

        try {
            $this->driver($appointment->external_calendar_type ?: null)->updateEvent($appointment);
        } catch (\Throwable $e) {
            Log::warning('CalendarSyncManager: Failed to update appointment', [
                'appointment_id' => $appointment->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Remove appointment from staff's connected calendar.
     */
    public function removeAppointment(Appointment $appointment): void
    {
        if (! $appointment->host_user_id || ! $appointment->external_event_id) {
            return;
        }

        try {
            $this->driver($appointment->external_calendar_type ?: null)->deleteEvent($appointment);
        } catch (\Throwable $e) {
            Log::warning('CalendarSyncManager: Failed to remove appointment', [
                'appointment_id' => $appointment->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Fetch external busy intervals for a staff member.
     *
     * @return array<int, array{start: string, end: string}>
     */
    public function getBusyIntervals(int $userId, Carbon $start, Carbon $end): array
    {
        try {
            return $this->driver()->getFreeBusy($userId, $start, $end);
        } catch (\Throwable $e) {
            return [];
        }
    }
}
