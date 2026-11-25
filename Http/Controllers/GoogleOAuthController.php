<?php

namespace Modules\Appointments\Http\Controllers;

use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Log;
use Modules\Appointments\Drivers\GoogleCalendarDriver;
use Modules\Appointments\Filament\Pages\MySchedulePage;
use Modules\Appointments\Models\AppointmentCalendarConnection;

class GoogleOAuthController extends Controller
{
    protected const STATE_SESSION_KEY = 'appointments_google_oauth_state';

    public function redirect(Request $request, GoogleCalendarDriver $driver): RedirectResponse
    {
        $userId = auth()->id();
        if (! $userId) {
            abort(403, 'Unauthorized');
        }

        if (! $driver->isConfigured()) {
            Notification::make()
                ->title('Google Calendar credentials missing')
                ->body('Please configure GOOGLE_CALENDAR_CLIENT_ID and GOOGLE_CALENDAR_CLIENT_SECRET before connecting.')
                ->danger()
                ->send();

            return redirect(MySchedulePage::getUrl());
        }

        $nonce = bin2hex(random_bytes(32));
        $request->session()->put(self::STATE_SESSION_KEY, [
            'nonce' => $nonce,
            'user_id' => (int) $userId,
        ]);

        return redirect()->away($driver->getAuthUrl((int) $userId, $nonce));
    }

    public function callback(Request $request, GoogleCalendarDriver $driver): RedirectResponse
    {
        $targetUrl = MySchedulePage::getUrl();
        $authenticatedUserId = auth()->id();

        if (! $authenticatedUserId) {
            abort(403, 'Unauthorized');
        }

        $expectedState = $request->session()->pull(self::STATE_SESSION_KEY);
        $providedState = (string) $request->query('state', '');

        $stateValid = is_array($expectedState)
            && ! empty($expectedState['nonce'])
            && is_string($expectedState['nonce'])
            && $providedState !== ''
            && hash_equals($expectedState['nonce'], $providedState)
            && ((int) ($expectedState['user_id'] ?? 0) === (int) $authenticatedUserId);

        if (! $stateValid) {
            Log::warning('Google OAuth callback rejected due to invalid or missing CSRF state', [
                'authenticated_user_id' => $authenticatedUserId,
                'ip' => $request->ip(),
            ]);

            Notification::make()
                ->title('Google connection failed')
                ->body('Invalid or expired OAuth state. Please start the connection again.')
                ->danger()
                ->send();

            return redirect($targetUrl);
        }

        $code = $request->query('code');

        if ($request->filled('error')) {
            Log::warning('Google OAuth callback returned error', [
                'error' => $request->query('error'),
                'error_description' => $request->query('error_description'),
                'user_id' => $authenticatedUserId,
            ]);
        }

        if (! $code) {
            Notification::make()
                ->title('Google connection cancelled')
                ->body('Authentication was cancelled or no authorization code was returned from Google.')
                ->warning()
                ->send();

            return redirect($targetUrl);
        }

        try {
            $driver->handleAuthCallback((string) $code, (int) $authenticatedUserId);

            Notification::make()
                ->title('Google Calendar connected')
                ->body('Your Google Calendar has been connected successfully!')
                ->success()
                ->send();

            return redirect($targetUrl);
        } catch (\Throwable $e) {
            Log::error('Google Calendar OAuth callback failed', [
                'user_id' => $authenticatedUserId,
                'exception' => $e->getMessage(),
            ]);

            Notification::make()
                ->title('Google connection failed')
                ->body('Failed to connect Google Calendar. Please try again or contact an administrator.')
                ->danger()
                ->send();

            return redirect($targetUrl);
        }
    }

    public function disconnect(Request $request): RedirectResponse
    {
        $userId = auth()->id();
        if ($userId) {
            AppointmentCalendarConnection::where('user_id', $userId)->where('provider', 'google')->delete();
        }

        Notification::make()
            ->title('Google Calendar disconnected')
            ->success()
            ->send();

        return redirect(MySchedulePage::getUrl());
    }
}
