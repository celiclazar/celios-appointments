<?php

namespace Modules\Appointments\Http\Controllers;

use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Appointments\Drivers\GoogleCalendarDriver;
use Modules\Appointments\Filament\Pages\MySchedulePage;
use Modules\Appointments\Models\AppointmentCalendarConnection;

class GoogleOAuthController extends Controller
{
    public function redirect(GoogleCalendarDriver $driver): RedirectResponse
    {
        $userId = auth()->id();
        if (! $userId) {
            abort(403, 'Unauthorized');
        }

        if (! $driver->isConfigured()) {
            Notification::make()
                ->title('Google Calendar credentials missing')
                ->body('Please set GOOGLE_CALENDAR_CLIENT_ID and GOOGLE_CALENDAR_CLIENT_SECRET in your .env file before connecting.')
                ->danger()
                ->send();

            return redirect(MySchedulePage::getUrl());
        }

        return redirect()->away($driver->getAuthUrl($userId));
    }

    public function callback(Request $request, GoogleCalendarDriver $driver): RedirectResponse
    {
        $targetUrl = MySchedulePage::getUrl();
        $code = $request->query('code');
        $stateRaw = $request->query('state');
        $state = json_decode((string) $stateRaw, true);
        $userId = $state['user_id'] ?? auth()->id();

        if ($request->filled('error')) {
            \Illuminate\Support\Facades\Log::warning('Google OAuth callback returned error', [
                'error' => $request->query('error'),
                'error_description' => $request->query('error_description'),
                'user_id' => $userId,
            ]);
        }

        if (! $code || ! $userId) {
            $errorDetail = $request->query('error_description') ?: $request->query('error');
            Notification::make()
                ->title('Google connection cancelled')
                ->body($errorDetail
                    ? "Google returned an error: {$errorDetail}"
                    : 'Authentication was cancelled or no authorization code was returned from Google.')
                ->warning()
                ->send();

            return redirect($targetUrl);
        }

        try {
            $driver->handleAuthCallback($code, (int) $userId);

            Notification::make()
                ->title('Google Calendar connected')
                ->body('Your Google Calendar has been connected successfully!')
                ->success()
                ->send();

            return redirect($targetUrl);
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Google connection failed')
                ->body('Failed to connect Google Calendar: ' . $e->getMessage())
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
