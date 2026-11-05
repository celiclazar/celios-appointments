<?php

namespace Modules\Appointments\Contracts;

use Carbon\Carbon;
use Modules\Appointments\Models\Appointment;
use Modules\Appointments\Models\AppointmentCalendarConnection;

interface CalendarDriverInterface
{
    /**
     * Get the OAuth authorization URL for the user to connect their calendar.
     */
    public function getAuthUrl(int $userId): string;

    /**
     * Handle OAuth callback and store credentials.
     */
    public function handleAuthCallback(string $code, int $userId): AppointmentCalendarConnection;

    /**
     * Create an event on the external calendar.
     *
     * @return string|null The external event ID, or null on failure
     */
    public function createEvent(Appointment $appointment): ?string;

    /**
     * Update an event on the external calendar.
     */
    public function updateEvent(Appointment $appointment): bool;

    /**
     * Delete/cancel an event on the external calendar.
     */
    public function deleteEvent(Appointment $appointment): bool;

    /**
     * Fetch busy intervals from the external calendar within a time range.
     *
     * @return array<int, array{start: string, end: string}>
     */
    public function getFreeBusy(int $userId, Carbon $start, Carbon $end): array;

    /**
     * Fetch external events from the calendar within a time range.
     *
     * @return array<int, array{id: string, summary: string, description: ?string, start: string, end: string, allDay: bool, htmlLink: ?string}>
     */
    public function getEvents(int $userId, Carbon $start, Carbon $end): array;
}
