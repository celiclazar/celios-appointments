<?php

namespace Modules\Appointments\Drivers;

use Modules\Appointments\Models\Appointment;

class IcsDriver
{
    /**
     * Generate an iCalendar (.ics) string for an appointment.
     */
    public function generateForAppointment(Appointment $appointment): string
    {
        $uid = $appointment->reference_code.'@'.parse_url(config('app.url'), PHP_URL_HOST);
        $summary = $this->escape($appointment->appointmentType?->displayTitle() ?: 'Appointment');
        $description = $this->escape("Appointment Reference: {$appointment->reference_code}\nCustomer: {$appointment->customer_name}");
        $location = $this->escape($appointment->meeting_url ?: $appointment->appointmentType?->location_details ?: 'Online');

        $dtStart = $appointment->start_at->copy()->setTimezone('UTC')->format('Ymd\THis\Z');
        $dtEnd = $appointment->end_at->copy()->setTimezone('UTC')->format('Ymd\THis\Z');
        $dtStamp = now()->setTimezone('UTC')->format('Ymd\THis\Z');

        $organizerEmail = $this->sanitizeEmail((string) config('mail.from.address', 'noreply@localhost'));
        $attendeeName = $this->escapeParam((string) $appointment->customer_name);
        $attendeeEmail = $this->sanitizeEmail((string) $appointment->customer_email);

        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Celios CMS//Appointments Engine//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:REQUEST',
            'BEGIN:VEVENT',
            "UID:{$uid}",
            "DTSTAMP:{$dtStamp}",
            "DTSTART:{$dtStart}",
            "DTEND:{$dtEnd}",
            "SUMMARY:{$summary}",
            "DESCRIPTION:{$description}",
            "LOCATION:{$location}",
            'STATUS:CONFIRMED',
            'ORGANIZER;CN="Celios":mailto:'.$organizerEmail,
            "ATTENDEE;CUTYPE=INDIVIDUAL;ROLE=REQ-PARTICIPANT;PARTSTAT=NEEDS-ACTION;CN=\"{$attendeeName}\":mailto:{$attendeeEmail}",
            'END:VEVENT',
            'END:VCALENDAR',
        ];

        return implode("\r\n", $lines)."\r\n";
    }

    /**
     * Generate web links for "Add to Calendar"
     */
    public function getAddToCalendarLinks(Appointment $appointment): array
    {
        $title = urlencode($appointment->appointmentType?->displayTitle() ?: 'Appointment');
        $details = urlencode("Reference: {$appointment->reference_code}\nHost: ".($appointment->hostUser?->name ?: 'Staff'));
        $location = urlencode($appointment->meeting_url ?: $appointment->appointmentType?->location_details ?: '');

        $startUtc = $appointment->start_at->copy()->setTimezone('UTC')->format('Ymd\THis\Z');
        $endUtc = $appointment->end_at->copy()->setTimezone('UTC')->format('Ymd\THis\Z');

        $googleUrl = "https://calendar.google.com/calendar/render?action=TEMPLATE&text={$title}&dates={$startUtc}/{$endUtc}&details={$details}&location={$location}";
        $outlookUrl = "https://outlook.live.com/calendar/0/deeplink/compose?subject={$title}&startdt={$startUtc}&enddt={$endUtc}&body={$details}&location={$location}";

        return [
            'google' => $googleUrl,
            'outlook' => $outlookUrl,
        ];
    }

    protected function escape(string $value): string
    {
        return str_replace(["\r\n", "\n", "\r", ',', ';'], ['\\n', '\\n', '\\n', '\,', '\;'], $value);
    }

    /**
     * Sanitize RFC 5545 quoted parameter values (strips quotes, colons, semicolons, and control chars).
     */
    protected function escapeParam(string $value): string
    {
        $clean = preg_replace('/[\x00-\x1F\x7F":;]/', '', $value) ?? '';

        return trim($clean);
    }

    protected function sanitizeEmail(string $email): string
    {
        return trim(preg_replace('/[\r\n\0\s]/', '', $email) ?? '');
    }
}
