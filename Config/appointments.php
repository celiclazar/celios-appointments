<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Default Scheduling Settings
    |--------------------------------------------------------------------------
    */
    'default_duration' => 30, // in minutes
    'default_slot_step' => 30, // slot step in minutes (e.g. 15, 30, 60)
    'default_buffer_before' => 0, // buffer time in minutes before appointment
    'default_buffer_after' => 10, // buffer time in minutes after appointment
    'min_booking_notice_hours' => 2, // minimum hours before slot can be booked
    'max_booking_ahead_days' => 60, // maximum days ahead appointments can be booked
    'cancellation_cutoff_hours' => 24, // hours before start when cancellation is allowed

    /*
    |--------------------------------------------------------------------------
    | Default Business Working Hours (Fallback when no staff schedule is set)
    |--------------------------------------------------------------------------
    | 0 = Sunday, 1 = Monday, ..., 6 = Saturday
    */
    'default_working_hours' => [
        1 => ['start' => '09:00', 'end' => '17:00'], // Monday
        2 => ['start' => '09:00', 'end' => '17:00'], // Tuesday
        3 => ['start' => '09:00', 'end' => '17:00'], // Wednesday
        4 => ['start' => '09:00', 'end' => '17:00'], // Thursday
        5 => ['start' => '09:00', 'end' => '17:00'], // Friday
    ],

    /*
    |--------------------------------------------------------------------------
    | Calendar Sync Drivers
    |--------------------------------------------------------------------------
    */
    'calendar' => [
        'default_driver' => env('APPOINTMENT_CALENDAR_DRIVER', 'google'),

        'google' => [
            'client_id' => env('GOOGLE_CALENDAR_CLIENT_ID', env('GOOGLE_CLIENT_ID', '')),
            'client_secret' => env('GOOGLE_CALENDAR_CLIENT_SECRET', env('GOOGLE_CLIENT_SECRET', '')),
            'redirect_uri' => env('GOOGLE_CALENDAR_REDIRECT_URI', env('GOOGLE_REDIRECT_URI', env('APP_URL') . '/admin/appointments/oauth/google/callback')),
            'scopes' => [
                'https://www.googleapis.com/auth/calendar.events',
                'https://www.googleapis.com/auth/calendar.readonly',
            ],
            // Automatically generate Google Meet link when creating an event
            'auto_create_meet' => env('GOOGLE_CALENDAR_AUTO_MEET', true),
        ],

        'outlook' => [
            'client_id' => env('OUTLOOK_CALENDAR_CLIENT_ID', ''),
            'client_secret' => env('OUTLOOK_CALENDAR_CLIENT_SECRET', ''),
            'redirect_uri' => env('OUTLOOK_CALENDAR_REDIRECT_URI', env('APP_URL') . '/admin/appointments/oauth/outlook/callback'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Ecosystem Integrations
    |--------------------------------------------------------------------------
    */
    'integrations' => [
        'auto_sync_crm_lead' => true,
        'require_payment_if_priced' => true,
    ],
];
