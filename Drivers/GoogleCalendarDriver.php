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

        $existing = AppointmentCalendarConnection::where('user_id', $userId)
            ->where('provider', 'google')
            ->first();

        $connection = AppointmentCalendarConnection::updateOrCreate(
            ['user_id' => $userId, 'provider' => 'google'],
            [
                'access_token' => $data['access_token'],
                'refresh_token' => $data['refresh_token'] ?? $existing?->refresh_token,
                'token_expires_at' => Carbon::now()->addSeconds($expiresIn),
                'calendar_id' => $existing?->calendar_id ?: 'primary',
                'sync_mode' => $existing?->sync_mode ?: 'two_way',
                'last_synced_at' => Carbon::now(),
            ]
        );

        return $connection;
    }

    public function verifyConnection(int $userId): bool
    {
        return filled($this->getValidAccessToken($userId));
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
        if (! $connection) {
            return null;
        }

        $calendarId = urlencode($connection->calendar_id ?: 'primary');
        $payload = $this->buildEventPayload($appointment);
        $baseUrl = "https://www.googleapis.com/calendar/v3/calendars/{$calendarId}/events";
        $url = $baseUrl;

        if ($this->autoCreateMeet) {
            $url .= '?conferenceDataVersion=1';
            $payload['conferenceData'] = [
                'createRequest' => [
                    'requestId' => 'meet-' . $appointment->reference_code . '-' . time(),
                    'conferenceSolutionKey' => ['type' => 'hangoutsMeet'],
                ],
            ];
        }

        $response = Http::withToken($accessToken)->post($url, $payload);

        if ($response->status() === 401) {
            $refreshedToken = $this->getValidAccessToken($hostId, true);
            if ($refreshedToken) {
                $accessToken = $refreshedToken;
                $response = Http::withToken($accessToken)->post($url, $payload);
            }
        }

        // Fallback without conferenceData if Google rejects conference creation on this calendar
        if (! $response->successful() && $this->autoCreateMeet && $response->status() === 400 && isset($payload['conferenceData'])) {
            Log::warning('Google Calendar Meet conference creation rejected, retrying without conferenceData', [
                'appointment_id' => $appointment->id,
                'response' => $response->json(),
            ]);
            unset($payload['conferenceData']);
            $response = Http::withToken($accessToken)->post($baseUrl, $payload);
        }

        if (! $response->successful()) {
            Log::error('Google Calendar event creation failed', [
                'appointment_id' => $appointment->id,
                'status' => $response->status(),
                'response' => $response->json() ?? $response->body(),
            ]);
            return null;
        }

        $event = $response->json();
        $eventId = $event['id'] ?? null;

        $updates = [
            'external_event_id' => $eventId,
            'external_calendar_type' => 'google',
        ];

        $meetingUrl = $event['hangoutLink'] ?? null;
        if (! $meetingUrl && ! empty($event['conferenceData']['entryPoints']) && is_array($event['conferenceData']['entryPoints'])) {
            foreach ($event['conferenceData']['entryPoints'] as $entryPoint) {
                if (($entryPoint['entryPointType'] ?? null) === 'video' && ! empty($entryPoint['uri'])) {
                    $meetingUrl = $entryPoint['uri'];
                    break;
                }
            }
        }

        if (! empty($meetingUrl)) {
            $updates['meeting_url'] = $meetingUrl;
        }

        $appointment->updateQuietly($updates);
        $this->touchLastSynced($connection, force: true);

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
        if (! $connection) {
            return false;
        }

        $calendarId = urlencode($connection->calendar_id ?: 'primary');
        $eventId = urlencode($appointment->external_event_id);
        $url = "https://www.googleapis.com/calendar/v3/calendars/{$calendarId}/events/{$eventId}";
        $payload = $this->buildEventPayload($appointment);

        $response = Http::withToken($accessToken)->patch($url, $payload);

        if ($response->status() === 401) {
            $refreshedToken = $this->getValidAccessToken($hostId, true);
            if ($refreshedToken) {
                $response = Http::withToken($refreshedToken)->patch($url, $payload);
            }
        }

        // If the event was removed directly in Google Calendar, recreate it so calendars stay in sync
        if (in_array($response->status(), [404, 410], true)) {
            $appointment->updateQuietly([
                'external_event_id' => null,
                'external_calendar_type' => null,
            ]);

            return filled($this->createEvent($appointment));
        }

        if (! $response->successful()) {
            Log::error('Google Calendar event update failed', [
                'appointment_id' => $appointment->id,
                'status' => $response->status(),
                'response' => $response->json() ?? $response->body(),
            ]);
            return false;
        }

        $this->touchLastSynced($connection, force: true);

        return true;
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
        if (! $connection) {
            return false;
        }

        $calendarId = urlencode($connection->calendar_id ?: 'primary');
        $eventId = urlencode($appointment->external_event_id);
        $url = "https://www.googleapis.com/calendar/v3/calendars/{$calendarId}/events/{$eventId}";

        $response = Http::withToken($accessToken)->delete($url);

        if ($response->status() === 401) {
            $refreshedToken = $this->getValidAccessToken($hostId, true);
            if ($refreshedToken) {
                $response = Http::withToken($refreshedToken)->delete($url);
            }
        }

        $deleted = $response->successful() || in_array($response->status(), [404, 410], true);

        if (! $deleted) {
            Log::warning('Google Calendar event deletion failed', [
                'appointment_id' => $appointment->id,
                'status' => $response->status(),
                'response' => $response->json() ?? $response->body(),
            ]);
            return false;
        }

        if ($appointment->exists) {
            $appointment->updateQuietly([
                'external_event_id' => null,
                'external_calendar_type' => null,
            ]);
        }

        $this->touchLastSynced($connection, force: true);

        return true;
    }

    public function getFreeBusy(int $userId, Carbon $start, Carbon $end): array
    {
        $accessToken = $this->getValidAccessToken($userId);
        if (! $accessToken) {
            return [];
        }

        $connection = AppointmentCalendarConnection::where('user_id', $userId)->where('provider', 'google')->first();
        if (! $connection) {
            return [];
        }

        $calendarId = $connection->calendar_id ?: 'primary';
        $payload = [
            'timeMin' => $start->toRfc3339String(),
            'timeMax' => $end->toRfc3339String(),
            'items' => [['id' => $calendarId]],
        ];

        $response = Http::withToken($accessToken)->post('https://www.googleapis.com/calendar/v3/freeBusy', $payload);

        if ($response->status() === 401) {
            $refreshedToken = $this->getValidAccessToken($userId, true);
            if ($refreshedToken) {
                $response = Http::withToken($refreshedToken)->post('https://www.googleapis.com/calendar/v3/freeBusy', $payload);
            }
        }

        if (! $response->successful()) {
            Log::warning("Failed to fetch Google Calendar freeBusy for user #{$userId}", [
                'status' => $response->status(),
                'response' => $response->json() ?? $response->body(),
            ]);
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
        $query = [
            'timeMin' => $start->toRfc3339String(),
            'timeMax' => $end->toRfc3339String(),
            'singleEvents' => 'true',
            'orderBy' => 'startTime',
            'maxResults' => 250,
        ];

        try {
            $response = Http::withToken($accessToken)
                ->timeout(6)
                ->get("https://www.googleapis.com/calendar/v3/calendars/{$calendarId}/events", $query);

            if ($response->status() === 401) {
                $refreshedToken = $this->getValidAccessToken($userId, true);
                if ($refreshedToken) {
                    $response = Http::withToken($refreshedToken)
                        ->timeout(6)
                        ->get("https://www.googleapis.com/calendar/v3/calendars/{$calendarId}/events", $query);
                }
            }

            if (! $response->successful()) {
                Log::warning("Failed to fetch Google Calendar events for user #{$userId}", [
                    'status' => $response->status(),
                    'response' => $response->json() ?? $response->body(),
                ]);
                return [];
            }

            $this->touchLastSynced($connection);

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
     * Build standard Google Calendar event payload from an Appointment.
     */
    protected function buildEventPayload(Appointment $appointment): array
    {
        $typeTitle = $appointment->appointmentType?->displayTitle() ?: 'Appointment';
        $summary = "{$typeTitle} - {$appointment->customer_name}";
        $contactDetails = array_filter([
            $appointment->customer_email,
            $appointment->customer_phone,
        ]);
        $contactLine = $contactDetails ? ' (' . implode(', ', $contactDetails) . ')' : '';
        $description = "Appointment Reference: {$appointment->reference_code}\nCustomer: {$appointment->customer_name}{$contactLine}";

        if (filled($appointment->customer_notes)) {
            $description .= "\nNotes: {$appointment->customer_notes}";
        }

        $payload = [
            'summary' => $summary,
            'description' => $description,
            'start' => [
                'dateTime' => $appointment->start_at->toRfc3339String(),
            ],
            'end' => [
                'dateTime' => $appointment->end_at->toRfc3339String(),
            ],
        ];

        if (filled($appointment->customer_email)) {
            $payload['attendees'] = [
                ['email' => $appointment->customer_email, 'displayName' => $appointment->customer_name],
            ];
        }

        return $payload;
    }

    /**
     * Update last_synced_at on the connection without flooding the database on every read.
     */
    protected function touchLastSynced(AppointmentCalendarConnection $connection, bool $force = false): void
    {
        if (! $force && $connection->last_synced_at && $connection->last_synced_at->gt(Carbon::now()->subMinutes(5))) {
            return;
        }

        $connection->update(['last_synced_at' => Carbon::now()]);
    }

    /**
     * Get a fresh access token using the stored refresh token.
     */
    protected function getValidAccessToken(int $userId, bool $forceRefresh = false): ?string
    {
        $connection = AppointmentCalendarConnection::where('user_id', $userId)
            ->where('provider', 'google')
            ->first();

        if (! $connection) {
            return null;
        }

        if (! $forceRefresh && ! $connection->isExpired() && filled($connection->access_token)) {
            return $connection->access_token;
        }

        if (blank($connection->refresh_token)) {
            return null;
        }

        $response = Http::asForm()->post('https://oauth2.googleapis.com/token', [
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'refresh_token' => $connection->refresh_token,
            'grant_type' => 'refresh_token',
        ]);

        if (! $response->successful()) {
            $errorData = $response->json();
            $errorCode = is_array($errorData) ? ($errorData['error'] ?? null) : null;

            Log::warning("Failed to refresh Google token for user #{$userId}", [
                'status' => $response->status(),
                'error' => $response->body(),
            ]);

            // Permanently expired or revoked grant (e.g. Google OAuth Testing mode 7-day expiry)
            if ($errorCode === 'invalid_grant') {
                $connection->update([
                    'access_token' => null,
                    'refresh_token' => null,
                ]);
            }

            return null;
        }

        $data = $response->json();
        $expiresIn = $data['expires_in'] ?? 3600;

        $updates = [
            'access_token' => $data['access_token'],
            'token_expires_at' => Carbon::now()->addSeconds($expiresIn),
        ];

        if (! empty($data['refresh_token'])) {
            $updates['refresh_token'] = $data['refresh_token'];
        }

        $connection->update($updates);

        return $data['access_token'];
    }
}
