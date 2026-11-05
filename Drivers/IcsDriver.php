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
        $uid = $appointment->reference_code . '@' . parse_url(config('app.url'), PHP_URL_HOST);
        $summary = $this->escape($appointment->appointmentType?->displayTitle() ?: 'Appointment');
        $description = $this->escape("Appointment Reference: {$appointment->reference_code}\nCustomer: {$appointment->customer_name}");
        $location = $this->escape($appointment->meeting_url ?: $appointment->appointmentType?->location_details ?: 'Online');

        $dtStart = $appointment->start_at->copy()->setTimezone('UTC')->format('Ymd\THis\Z');
        $dtEnd = $appointment->end_at->copy()->setTimezone('UTC')->format('Ymd\THis\Z');
        $dtStamp = now()->setTimezone('UTC')->format('Ymd\THis\Z');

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
            "STATUS:CONFIRMED",
            "ORGANIZER;CN=\"Celios\":mailto:" . config('mail.from.address'),
            "ATTENDEE;CUTYPE=INDIVIDUAL;ROLE=REQ-PARTICIPANT;PARTSTAT=NEEDS-ACTION;CN=\"{$this->escape($appointment->customer_name)}\":mailto:{$appointment->customer_email}",
            'END:VEVENT',
            'END:VCALENDAR',
        ];

        return implode("\r\n", $lines) . "\r\n";
    }

    /**
     * Generate web links for "Add to Calendar"
     */
    public function getAddToCalendarLinks(Appointment $appointment): array
    {
        $title = urlencode($appointment->appointmentType?->displayTitle() ?: 'Appointment');
        $details = urlencode("Reference: {$appointment->reference_code}\nHost: " . ($appointment->hostUser?->name ?: 'Staff'));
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
}
