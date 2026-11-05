<?php

namespace Modules\Appointments\Drivers;

use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Modules\Appointments\Contracts\CalendarDriverInterface;
use Modules\Appointments\Models\Appointment;
use Modules\Appointments\Models\AppointmentCalendarConnection;

class GoogleCalendarDriver implements CalendarDriverInterface
{
    protected string $clientId;
    protected string $clientSecret;
    protected string $redirectUri;
    protected array $scopes;
    protected bool $autoCreateMeet;

    public function __construct()
    {
        $rawClientId = config('appointments.calendar.google.client_id');
        if ($rawClientId === null) {
            $rawClientId = config('services.google.client_id')
                ?? env('GOOGLE_CALENDAR_CLIENT_ID')
                ?? env('GOOGLE_CLIENT_ID')
                ?? '';
        }
        $this->clientId = trim((string) $rawClientId);

        $rawClientSecret = config('appointments.calendar.google.client_secret');
        if ($rawClientSecret === null) {
            $rawClientSecret = config('services.google.client_secret')
                ?? env('GOOGLE_CALENDAR_CLIENT_SECRET')
                ?? env('GOOGLE_CLIENT_SECRET')
                ?? '';
        }
        $this->clientSecret = trim((string) $rawClientSecret);
        $this->redirectUri = (string) (
            config('appointments.calendar.google.redirect_uri')
            ?: env('GOOGLE_CALENDAR_REDIRECT_URI')
            ?: env('GOOGLE_REDIRECT_URI')
            ?: url('/admin/appointments/oauth/google/callback')
        );
        $this->scopes = config('appointments.calendar.google.scopes', [
            'https://www.googleapis.com/auth/calendar.events',
            'https://www.googleapis.com/auth/calendar.readonly',
        ]);
        $this->autoCreateMeet = (bool) config('appointments.calendar.google.auto_create_meet', true);
    }

    public function isConfigured(): bool
    {
        return ! empty($this->clientId) && ! empty($this->clientSecret);
    }

    public function getClientId(): string
    {
        return $this->clientId;
    }

    public function getAuthUrl(int $userId): string
    {
        $params = http_build_query([
            'client_id' => $this->clientId,
            'redirect_uri' => $this->redirectUri,
            'response_type' => 'code',
            'scope' => implode(' ', $this->scopes),
            'access_type' => 'offline',
            'prompt' => 'consent',
            'state' => json_encode(['user_id' => $userId]),
        ]);

        return 'https://accounts.google.com/o/oauth2/v2/auth?' . $params;
    }

    public function handleAuthCallback(string $code, int $userId): AppointmentCalendarConnection
    {
        $response = Http::asForm()->post('https://oauth2.googleapis.com/token', [
            'code' => $code,
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'redirect_uri' => $this->redirectUri,
            'grant_type' => 'authorization_code',
        ]);

        if (! $response->successful()) {
            Log::error('Google OAuth token exchange failed', ['response' => $response->json()]);
            throw new \RuntimeException('Failed to exchange Google OAuth code: ' . $response->body());
        }

        $data = $response->json();
        $expiresIn = $data['expires_in'] ?? 3600;

        $connection = AppointmentCalendarConnection::updateOrCreate(
            ['user_id' => $userId, 'provider' => 'google'],
            [
                'access_token' => $data['access_token'],
                'refresh_token' => $data['refresh_token'] ?? null,
                'token_expires_at' => Carbon::now()->addSeconds($expiresIn),
                'calendar_id' => 'primary',
                'sync_mode' => 'two_way',
                'last_synced_at' => Carbon::now(),
            ]
        );

        return $connection;
    }

    public function createEvent(Appointment $appointment): ?string
    {
        $hostId = $appointment->host_user_id;
        if (! $hostId) {
            return null;
        }

        $accessToken = $this->getValidAccessToken($hostId);
        if (! $accessToken) {
            return null;
        }

        $connection = AppointmentCalendarConnection::where('user_id', $hostId)->where('provider', 'google')->first();
        $calendarId = urlencode($connection->calendar_id ?: 'primary');

        $typeTitle = $appointment->appointmentType?->displayTitle() ?: 'Appointment';
        $summary = "{$typeTitle} - {$appointment->customer_name}";
        $description = "Appointment Reference: {$appointment->reference_code}\nCustomer: {$appointment->customer_name} ({$appointment->customer_email}, {$appointment->customer_phone})";

        $payload = [
            'summary' => $summary,
            'description' => $description,
            'start' => [
                'dateTime' => $appointment->start_at->toRfc3339String(),
            ],
            'end' => [
                'dateTime' => $appointment->end_at->toRfc3339String(),
            ],
            'attendees' => [
                ['email' => $appointment->customer_email, 'displayName' => $appointment->customer_name],
            ],
        ];

        $url = "https://www.googleapis.com/calendar/v3/calendars/{$calendarId}/events";

        if ($this->autoCreateMeet) {
            $url .= '?conferenceDataVersion=1';
            $payload['conferenceData'] = [
                'createRequest' => [
                    'requestId' => 'meet-' . $appointment->reference_code,
                    'conferenceSolutionKey' => ['type' => 'hangoutsMeet'],
                ],
            ];
        }

        $response = Http::withToken($accessToken)->post($url, $payload);

        if (! $response->successful()) {
            Log::error('Google Calendar event creation failed', ['response' => $response->json()]);
            return null;
        }

        $event = $response->json();
        $eventId = $event['id'] ?? null;

        $updates = [
            'external_event_id' => $eventId,
            'external_calendar_type' => 'google',
        ];

        if (! empty($event['hangoutLink'])) {
            $updates['meeting_url'] = $event['hangoutLink'];
        }

        $appointment->updateQuietly($updates);

        return $eventId;
    }

    public function updateEvent(Appointment $appointment): bool
    {
        $hostId = $appointment->host_user_id;
        if (! $hostId || ! $appointment->external_event_id) {
            return false;
        }

        $accessToken = $this->getValidAccessToken($hostId);
        if (! $accessToken) {
            return false;
        }

        $connection = AppointmentCalendarConnection::where('user_id', $hostId)->where('provider', 'google')->first();
        $calendarId = urlencode($connection->calendar_id ?: 'primary');
        $eventId = urlencode($appointment->external_event_id);

        $payload = [
            'start' => [
                'dateTime' => $appointment->start_at->toRfc3339String(),
            ],
            'end' => [
                'dateTime' => $appointment->end_at->toRfc3339String(),
            ],
        ];

        $response = Http::withToken($accessToken)->patch(
            "https://www.googleapis.com/calendar/v3/calendars/{$calendarId}/events/{$eventId}",
            $payload
        );

        return $response->successful();
    }

    public function deleteEvent(Appointment $appointment): bool
    {
        $hostId = $appointment->host_user_id;
        if (! $hostId || ! $appointment->external_event_id) {
            return false;
        }

        $accessToken = $this->getValidAccessToken($hostId);
        if (! $accessToken) {
            return false;
        }

        $connection = AppointmentCalendarConnection::where('user_id', $hostId)->where('provider', 'google')->first();
        $calendarId = urlencode($connection->calendar_id ?: 'primary');
        $eventId = urlencode($appointment->external_event_id);

        $response = Http::withToken($accessToken)->delete(
            "https://www.googleapis.com/calendar/v3/calendars/{$calendarId}/events/{$eventId}"
        );

        return $response->successful();
    }

    public function getFreeBusy(int $userId, Carbon $start, Carbon $end): array
    {
        $accessToken = $this->getValidAccessToken($userId);
        if (! $accessToken) {
            return [];
        }

        $connection = AppointmentCalendarConnection::where('user_id', $userId)->where('provider', 'google')->first();
        $calendarId = $connection->calendar_id ?: 'primary';

        $response = Http::withToken($accessToken)->post('https://www.googleapis.com/calendar/v3/freeBusy', [
            'timeMin' => $start->toRfc3339String(),
            'timeMax' => $end->toRfc3339String(),
            'items' => [['id' => $calendarId]],
        ]);

        if (! $response->successful()) {
            return [];
        }

        $calendars = $response->json('calendars', []);
        $busyList = $calendars[$calendarId]['busy'] ?? [];

        return $busyList;
    }

    public function getEvents(int $userId, Carbon $start, Carbon $end): array
    {
        $accessToken = $this->getValidAccessToken($userId);
        if (! $accessToken) {
            return [];
        }

        $connection = AppointmentCalendarConnection::where('user_id', $userId)
            ->where('provider', 'google')
            ->first();

        if (! $connection) {
            return [];
        }

        $calendarId = urlencode($connection->calendar_id ?: 'primary');

        try {
            $response = Http::withToken($accessToken)
                ->timeout(6)
                ->get("https://www.googleapis.com/calendar/v3/calendars/{$calendarId}/events", [
                    'timeMin' => $start->toRfc3339String(),
                    'timeMax' => $end->toRfc3339String(),
                    'singleEvents' => 'true',
                    'orderBy' => 'startTime',
                    'maxResults' => 250,
                ]);

            if (! $response->successful()) {
                Log::warning("Failed to fetch Google Calendar events for user #{$userId}", ['response' => $response->json()]);
                return [];
            }

            $items = $response->json('items', []);
            $events = [];

            foreach ($items as $item) {
                if (($item['status'] ?? '') === 'cancelled') {
                    continue;
                }

                $isAllDay = false;
                $startStr = $item['start']['dateTime'] ?? null;
                if (! $startStr && isset($item['start']['date'])) {
                    $startStr = $item['start']['date'];
                    $isAllDay = true;
                }

                $endStr = $item['end']['dateTime'] ?? null;
                if (! $endStr && isset($item['end']['date'])) {
                    $endStr = $item['end']['date'];
                }

                if (! $startStr || ! $endStr) {
                    continue;
                }

                $events[] = [
                    'id' => $item['id'] ?? uniqid('ge_'),
                    'summary' => $item['summary'] ?? '(No Title)',
                    'description' => $item['description'] ?? null,
                    'start' => $startStr,
                    'end' => $endStr,
                    'allDay' => $isAllDay,
                    'htmlLink' => $item['htmlLink'] ?? null,
                ];
            }

            return $events;
        } catch (\Throwable $e) {
            Log::warning("Error fetching Google Calendar events for user #{$userId}: " . $e->getMessage());
            return [];
        }
    }

    /**
     * Get a fresh access token using the stored refresh token.
     */
    protected function getValidAccessToken(int $userId): ?string
    {
        $connection = AppointmentCalendarConnection::where('user_id', $userId)
            ->where('provider', 'google')
            ->first();

        if (! $connection || ! $connection->refresh_token) {
            return null;
        }

        if (! $connection->isExpired() && filled($connection->access_token)) {
            return $connection->access_token;
        }

        $response = Http::asForm()->post('https://oauth2.googleapis.com/token', [
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'refresh_token' => $connection->refresh_token,
            'grant_type' => 'refresh_token',
        ]);

        if (! $response->successful()) {
            Log::warning("Failed to refresh Google token for user #{$userId}", ['error' => $response->body()]);
            return null;
        }

        $data = $response->json();
        $expiresIn = $data['expires_in'] ?? 3600;

        $connection->update([
            'access_token' => $data['access_token'],
            'token_expires_at' => Carbon::now()->addSeconds($expiresIn),
        ]);

        return $data['access_token'];
    }
}
