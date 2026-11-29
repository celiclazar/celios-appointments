<?php

namespace Modules\Appointments\Drivers;

use Carbon\Carbon;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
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

    /** @var array<int, string> */
    protected array $scopes;

    protected bool $autoCreateMeet;

    protected int $connectTimeout;

    protected int $timeout;

    public function __construct()
    {
        $rawClientId = config('appointments.calendar.google.client_id');
        if ($rawClientId === null || $rawClientId === '') {
            $rawClientId = config('services.google.client_id') ?? '';
        }
        $this->clientId = trim((string) $rawClientId);

        $rawClientSecret = config('appointments.calendar.google.client_secret');
        if ($rawClientSecret === null || $rawClientSecret === '') {
            $rawClientSecret = config('services.google.client_secret') ?? '';
        }
        $this->clientSecret = trim((string) $rawClientSecret);
        $this->redirectUri = (string) (
            config('appointments.calendar.google.redirect_uri')
            ?: url('/admin/appointments/oauth/google/callback')
        );
        $this->scopes = (array) config('appointments.calendar.google.scopes', [
            'https://www.googleapis.com/auth/calendar.events',
            'https://www.googleapis.com/auth/calendar.readonly',
        ]);
        $this->autoCreateMeet = (bool) config('appointments.calendar.google.auto_create_meet', true);
        $this->connectTimeout = max(1, (int) config('appointments.calendar.google.connect_timeout', 5));
        $this->timeout = max(2, (int) config('appointments.calendar.google.timeout', 10));
    }

    public function isConfigured(): bool
    {
        return ! empty($this->clientId) && ! empty($this->clientSecret);
    }

    public function getClientId(): string
    {
        return $this->clientId;
    }

    public function getAuthUrl(int $userId, ?string $state = null): string
    {
        $stateParam = $state ?? hash_hmac('sha256', $userId.'|'.bin2hex(random_bytes(16)), (string) config('app.key'));

        $params = http_build_query([
            'client_id' => $this->clientId,
            'redirect_uri' => $this->redirectUri,
            'response_type' => 'code',
            'scope' => implode(' ', $this->scopes),
            'access_type' => 'offline',
            'prompt' => 'consent',
            'state' => $stateParam,
        ]);

        return 'https://accounts.google.com/o/oauth2/v2/auth?'.$params;
    }

    public function handleAuthCallback(string $code, int $userId): AppointmentCalendarConnection
    {
        $response = $this->httpClient()->asForm()->post('https://oauth2.googleapis.com/token', [
            'code' => $code,
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'redirect_uri' => $this->redirectUri,
            'grant_type' => 'authorization_code',
        ]);

        if (! $response->successful()) {
            Log::error('Google OAuth token exchange failed', ['status' => $response->status()]);
            throw new \RuntimeException('Failed to exchange Google OAuth code.');
        }

        $data = $response->json();
        if (! is_array($data) || empty($data['access_token'])) {
            Log::error('Google OAuth token response missing access_token');
            throw new \RuntimeException('Google OAuth token response did not include an access token.');
        }

        $expiresIn = max(60, (int) ($data['expires_in'] ?? 3600));

        $existing = AppointmentCalendarConnection::where('user_id', $userId)
            ->where('provider', 'google')
            ->first();

        return AppointmentCalendarConnection::updateOrCreate(
            ['user_id' => $userId, 'provider' => 'google'],
            [
                'access_token' => $data['access_token'],
                'refresh_token' => $data['refresh_token'] ?? $existing?->refresh_token,
                'token_expires_at' => Carbon::now()->addSeconds($expiresIn),
                'calendar_id' => $existing?->calendar_id ?: 'primary',
                'sync_mode' => $existing?->sync_mode ?: AppointmentCalendarConnection::SYNC_MODE_TWO_WAY,
                'last_synced_at' => Carbon::now(),
            ]
        );
    }

    /**
     * Best-effort OAuth token revocation with Google on disconnect.
     */
    public function revokeToken(AppointmentCalendarConnection $connection): void
    {
        $token = $connection->refresh_token ?: $connection->access_token;
        if (blank($token)) {
            return;
        }

        try {
            $this->httpClient()
                ->timeout(5)
                ->asForm()
                ->post('https://oauth2.googleapis.com/revoke', [
                    'token' => $token,
                ]);
        } catch (\Throwable $e) {
            Log::warning('Google OAuth token revocation failed during disconnect', [
                'user_id' => $connection->user_id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function verifyConnection(int $userId): bool
    {
        $connection = $this->findConnection($userId);

        return $connection !== null && filled($this->getValidAccessTokenForConnection($connection));
    }

    public function createEvent(Appointment $appointment): ?string
    {
        $hostId = $appointment->host_user_id;
        if (! $hostId) {
            return null;
        }

        $connection = $this->findConnection((int) $hostId);
        if (! $connection || ! $connection->canPush()) {
            return null;
        }

        $accessToken = $this->getValidAccessTokenForConnection($connection);
        if (! $accessToken) {
            return null;
        }

        $calendarId = urlencode($connection->calendar_id ?: 'primary');
        $payload = $this->buildEventPayload($appointment);
        $baseUrl = "https://www.googleapis.com/calendar/v3/calendars/{$calendarId}/events";
        $url = $baseUrl;

        $shouldCreateMeet = $this->autoCreateMeet
            || ($appointment->appointmentType?->location_type === 'virtual_google_meet');

        if ($shouldCreateMeet) {
            $url .= '?conferenceDataVersion=1';
            $payload['conferenceData'] = [
                'createRequest' => [
                    'requestId' => 'meet-'.$appointment->reference_code.'-'.time(),
                    'conferenceSolutionKey' => ['type' => 'hangoutsMeet'],
                ],
            ];
        }

        $response = $this->httpClient($accessToken)->post($url, $payload);

        if ($response->status() === 401) {
            $refreshedToken = $this->getValidAccessTokenForConnection($connection, true);
            if ($refreshedToken) {
                $accessToken = $refreshedToken;
                $response = $this->httpClient($accessToken)->post($url, $payload);
            }
        }

        // Fallback without conferenceData if Google rejects conference creation on this calendar
        if (! $response->successful() && $shouldCreateMeet && $response->status() === 400 && isset($payload['conferenceData'])) {
            Log::warning('Google Calendar Meet conference creation rejected, retrying without conferenceData', [
                'appointment_id' => $appointment->id,
                'response' => $response->json(),
            ]);
            unset($payload['conferenceData']);
            $response = $this->httpClient($accessToken)->post($baseUrl, $payload);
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
        $eventId = is_array($event) ? ($event['id'] ?? null) : null;

        $updates = [
            'external_event_id' => $eventId,
            'external_calendar_type' => 'google',
        ];

        $meetingUrl = is_array($event) ? ($event['hangoutLink'] ?? null) : null;
        if (! $meetingUrl && is_array($event) && ! empty($event['conferenceData']['entryPoints']) && is_array($event['conferenceData']['entryPoints'])) {
            foreach ($event['conferenceData']['entryPoints'] as $entryPoint) {
                if (($entryPoint['entryPointType'] ?? null) === 'video' && ! empty($entryPoint['uri'])) {
                    $meetingUrl = $entryPoint['uri'];
                    break;
                }
            }
        }

        if (is_string($meetingUrl) && preg_match('#^https://#i', $meetingUrl) === 1) {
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

        $connection = $this->findConnection((int) $hostId);
        if (! $connection || ! $connection->canPush()) {
            return false;
        }

        $accessToken = $this->getValidAccessTokenForConnection($connection);
        if (! $accessToken) {
            return false;
        }

        $calendarId = urlencode($connection->calendar_id ?: 'primary');
        $eventId = urlencode($appointment->external_event_id);
        $url = "https://www.googleapis.com/calendar/v3/calendars/{$calendarId}/events/{$eventId}";
        $payload = $this->buildEventPayload($appointment);

        $response = $this->httpClient($accessToken)->patch($url, $payload);

        if ($response->status() === 401) {
            $refreshedToken = $this->getValidAccessTokenForConnection($connection, true);
            if ($refreshedToken) {
                $response = $this->httpClient($refreshedToken)->patch($url, $payload);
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

        $connection = $this->findConnection((int) $hostId);
        if (! $connection || ! $connection->canPush()) {
            return false;
        }

        $accessToken = $this->getValidAccessTokenForConnection($connection);
        if (! $accessToken) {
            return false;
        }

        $calendarId = urlencode($connection->calendar_id ?: 'primary');
        $eventId = urlencode($appointment->external_event_id);
        $url = "https://www.googleapis.com/calendar/v3/calendars/{$calendarId}/events/{$eventId}";

        $response = $this->httpClient($accessToken)->delete($url);

        if ($response->status() === 401) {
            $refreshedToken = $this->getValidAccessTokenForConnection($connection, true);
            if ($refreshedToken) {
                $response = $this->httpClient($refreshedToken)->delete($url);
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
        $connection = $this->findConnection($userId);
        if (! $connection || ! $connection->canPull()) {
            return [];
        }

        $accessToken = $this->getValidAccessTokenForConnection($connection);
        if (! $accessToken) {
            return [];
        }

        $calendarId = $connection->calendar_id ?: 'primary';
        $payload = [
            'timeMin' => $start->toRfc3339String(),
            'timeMax' => $end->toRfc3339String(),
            'items' => [['id' => $calendarId]],
        ];

        $response = $this->httpClient($accessToken)->post('https://www.googleapis.com/calendar/v3/freeBusy', $payload);

        if ($response->status() === 401) {
            $refreshedToken = $this->getValidAccessTokenForConnection($connection, true);
            if ($refreshedToken) {
                $response = $this->httpClient($refreshedToken)->post('https://www.googleapis.com/calendar/v3/freeBusy', $payload);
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

        return is_array($calendars[$calendarId]['busy'] ?? null)
            ? $calendars[$calendarId]['busy']
            : [];
    }

    public function getEvents(int $userId, Carbon $start, Carbon $end): array
    {
        $connection = $this->findConnection($userId);
        if (! $connection || ! $connection->canPull()) {
            return [];
        }

        $accessToken = $this->getValidAccessTokenForConnection($connection);
        if (! $accessToken) {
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
            $response = $this->httpClient($accessToken)
                ->timeout(min(6, $this->timeout))
                ->get("https://www.googleapis.com/calendar/v3/calendars/{$calendarId}/events", $query);

            if ($response->status() === 401) {
                $refreshedToken = $this->getValidAccessTokenForConnection($connection, true);
                if ($refreshedToken) {
                    $response = $this->httpClient($refreshedToken)
                        ->timeout(min(6, $this->timeout))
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
            if (! is_array($items)) {
                return [];
            }

            $events = [];

            foreach ($items as $item) {
                if (! is_array($item) || ($item['status'] ?? '') === 'cancelled') {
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

                $htmlLink = isset($item['htmlLink']) && is_string($item['htmlLink'])
                    && preg_match('#^https://#i', $item['htmlLink']) === 1
                    ? $item['htmlLink']
                    : null;

                $events[] = [
                    'id' => $item['id'] ?? uniqid('ge_'),
                    'summary' => $item['summary'] ?? '(No Title)',
                    'description' => $item['description'] ?? null,
                    'start' => $startStr,
                    'end' => $endStr,
                    'allDay' => $isAllDay,
                    'htmlLink' => $htmlLink,
                ];
            }

            return $events;
        } catch (\Throwable $e) {
            Log::warning("Error fetching Google Calendar events for user #{$userId}: ".$e->getMessage());

            return [];
        }
    }

    /**
     * Build standard Google Calendar event payload from an Appointment.
     *
     * @return array<string, mixed>
     */
    protected function buildEventPayload(Appointment $appointment): array
    {
        $typeTitle = $appointment->appointmentType?->displayTitle() ?: 'Appointment';
        $summary = "{$typeTitle} - {$appointment->customer_name}";
        $contactDetails = array_filter([
            $appointment->customer_email,
            $appointment->customer_phone,
        ]);
        $contactLine = $contactDetails ? ' ('.implode(', ', $contactDetails).')' : '';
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

        if (filled($appointment->appointmentType?->location_details)) {
            $payload['location'] = (string) $appointment->appointmentType->location_details;
        }

        if (filled($appointment->customer_email)) {
            $payload['attendees'] = [
                ['email' => $appointment->customer_email, 'displayName' => $appointment->customer_name],
            ];
        }

        return $payload;
    }

    protected function findConnection(int $userId): ?AppointmentCalendarConnection
    {
        return AppointmentCalendarConnection::where('user_id', $userId)
            ->where('provider', 'google')
            ->first();
    }

    protected function httpClient(?string $bearerToken = null): PendingRequest
    {
        $request = Http::connectTimeout($this->connectTimeout)
            ->timeout($this->timeout);

        return $bearerToken !== null ? $request->withToken($bearerToken) : $request;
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
     * Get a fresh access token using the stored refresh token, protected by a cache lock
     * to prevent concurrent refresh races.
     */
    protected function getValidAccessTokenForConnection(
        AppointmentCalendarConnection $connection,
        bool $forceRefresh = false
    ): ?string {
        if (! $forceRefresh && ! $connection->isExpired() && filled($connection->access_token)) {
            return $connection->access_token;
        }

        if (blank($connection->refresh_token)) {
            return null;
        }

        $refreshCallback = function () use ($connection, $forceRefresh): ?string {
            $fresh = $connection->fresh();
            if (! $fresh) {
                return null;
            }

            if (! $forceRefresh && ! $fresh->isExpired() && filled($fresh->access_token)) {
                return $fresh->access_token;
            }

            if (blank($fresh->refresh_token)) {
                return null;
            }

            $response = $this->httpClient()->asForm()->post('https://oauth2.googleapis.com/token', [
                'client_id' => $this->clientId,
                'client_secret' => $this->clientSecret,
                'refresh_token' => $fresh->refresh_token,
                'grant_type' => 'refresh_token',
            ]);

            if (! $response->successful()) {
                $errorData = $response->json();
                $errorCode = is_array($errorData) ? ($errorData['error'] ?? null) : null;

                Log::warning("Failed to refresh Google token for user #{$fresh->user_id}", [
                    'status' => $response->status(),
                    'error_code' => $errorCode,
                ]);

                // Permanently expired or revoked grant (e.g. Google OAuth Testing mode 7-day expiry)
                if ($errorCode === 'invalid_grant') {
                    $fresh->update([
                        'access_token' => null,
                        'refresh_token' => null,
                    ]);
                }

                return null;
            }

            $data = $response->json();
            if (! is_array($data) || empty($data['access_token'])) {
                return null;
            }

            $expiresIn = max(60, (int) ($data['expires_in'] ?? 3600));

            $updates = [
                'access_token' => $data['access_token'],
                'token_expires_at' => Carbon::now()->addSeconds($expiresIn),
            ];

            if (! empty($data['refresh_token'])) {
                $updates['refresh_token'] = $data['refresh_token'];
            }

            $fresh->update($updates);
            $connection->refresh();

            return $data['access_token'];
        };

        try {
            $lock = Cache::lock("appointments:google-token-refresh:{$connection->user_id}", 15);

            return $lock->block(5, $refreshCallback);
        } catch (\Throwable) {
            return $refreshCallback();
        }
    }
}
