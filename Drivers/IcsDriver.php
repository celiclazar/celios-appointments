<?php

namespace Modules\Appointments\Drivers;

use Modules\Appointments\Models\Appointment;

class IcsDriver
{
    /**
     * Generate an RFC 5545 compliant iCalendar (.ics) string for an appointment.
     */
    public function generateForAppointment(Appointment $appointment): string
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost';
        $uid = $appointment->reference_code.'@'.$host;
        $summary = $this->escape($appointment->appointmentType?->displayTitle() ?: 'Appointment');
        $description = $this->escape("Appointment Reference: {$appointment->reference_code}\nCustomer: {$appointment->customer_name}");
        $location = $this->escape($appointment->meeting_url ?: $appointment->appointmentType?->location_details ?: 'Online');

        $dtStart = $appointment->start_at->copy()->setTimezone('UTC')->format('Ymd\THis\Z');
        $dtEnd = $appointment->end_at->copy()->setTimezone('UTC')->format('Ymd\THis\Z');
        $dtStamp = now()->setTimezone('UTC')->format('Ymd\THis\Z');

        $organizerName = $this->escapeParam((string) config('mail.from.name', config('app.name', 'Celios')));
        $organizerEmail = $this->sanitizeEmail((string) config('mail.from.address', 'noreply@localhost'));
        $attendeeName = $this->escapeParam((string) $appointment->customer_name);
        $attendeeEmail = $this->sanitizeEmail((string) $appointment->customer_email);

        $method = $appointment->isCancelled() ? 'CANCEL' : 'REQUEST';
        $status = match ($appointment->status) {
            Appointment::STATUS_CANCELLED => 'CANCELLED',
            Appointment::STATUS_PENDING => 'TENTATIVE',
            default => 'CONFIRMED',
        };

        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Celios CMS//Appointments Engine//EN',
            'CALSCALE:GREGORIAN',
            "METHOD:{$method}",
            'BEGIN:VEVENT',
            "UID:{$uid}",
            "DTSTAMP:{$dtStamp}",
            "DTSTART:{$dtStart}",
            "DTEND:{$dtEnd}",
            $this->foldLine("SUMMARY:{$summary}"),
            $this->foldLine("DESCRIPTION:{$description}"),
            $this->foldLine("LOCATION:{$location}"),
            "STATUS:{$status}",
            "ORGANIZER;CN=\"{$organizerName}\":mailto:{$organizerEmail}",
            "ATTENDEE;CUTYPE=INDIVIDUAL;ROLE=REQ-PARTICIPANT;PARTSTAT=NEEDS-ACTION;CN=\"{$attendeeName}\":mailto:{$attendeeEmail}",
            'END:VEVENT',
            'END:VCALENDAR',
        ];

        return implode("\r\n", $lines)."\r\n";
    }

    /**
     * Generate web links for "Add to Calendar".
     *
     * @return array{google: string, outlook: string}
     */
    public function getAddToCalendarLinks(Appointment $appointment): array
    {
        $title = urlencode($appointment->appointmentType?->displayTitle() ?: 'Appointment');
        $details = urlencode("Reference: {$appointment->reference_code}\nHost: ".($appointment->hostUser?->name ?: 'Staff'));
        $location = urlencode($appointment->meeting_url ?: $appointment->appointmentType?->location_details ?: '');

        $startGoogle = $appointment->start_at->copy()->setTimezone('UTC')->format('Ymd\THis\Z');
        $endGoogle = $appointment->end_at->copy()->setTimezone('UTC')->format('Ymd\THis\Z');

        $startOutlook = urlencode($appointment->start_at->copy()->setTimezone('UTC')->format('Y-m-d\TH:i:s\Z'));
        $endOutlook = urlencode($appointment->end_at->copy()->setTimezone('UTC')->format('Y-m-d\TH:i:s\Z'));

        $googleUrl = "https://calendar.google.com/calendar/render?action=TEMPLATE&text={$title}&dates={$startGoogle}/{$endGoogle}&details={$details}&location={$location}";
        $outlookUrl = "https://outlook.live.com/calendar/0/deeplink/compose?subject={$title}&startdt={$startOutlook}&enddt={$endOutlook}&body={$details}&location={$location}";

        return [
            'google' => $googleUrl,
            'outlook' => $outlookUrl,
        ];
    }

    /**
     * Escape text values per RFC 5545 Section 3.3.11 (backslash MUST be escaped first).
     */
    protected function escape(string $value): string
    {
        return str_replace(
            ['\\', "\r\n", "\n", "\r", ',', ';'],
            ['\\\\', '\\n', '\\n', '\\n', '\,', '\;'],
            $value
        );
    }

    /**
     * Fold lines longer than 75 octets per RFC 5545 Section 3.1, preserving UTF-8 character boundaries.
     */
    protected function foldLine(string $line): string
    {
        if (strlen($line) <= 75) {
            return $line;
        }

        $result = '';
        $current = '';
        $limit = 75;
        $chars = preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY) ?: str_split($line);

        foreach ($chars as $char) {
            if (strlen($current) + strlen($char) > $limit) {
                $result .= ($result !== '' ? "\r\n " : '').$current;
                $current = $char;
                $limit = 74; // Account for leading single space on continuation lines
            } else {
                $current .= $char;
            }
        }

        if ($current !== '') {
            $result .= ($result !== '' ? "\r\n " : '').$current;
        }

        return $result;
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
