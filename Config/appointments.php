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
    'cancellation_cutoff_hours' => 24, // hours before start when customer cancellation/reschedule is allowed

    /*
    |--------------------------------------------------------------------------
    | Default Business Working Hours (Fallback ONLY when no schedule exists)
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
            'redirect_uri' => env('GOOGLE_CALENDAR_REDIRECT_URI', env('GOOGLE_REDIRECT_URI', env('APP_URL').'/admin/appointments/oauth/google/callback')),
            'scopes' => [
                'https://www.googleapis.com/auth/calendar.events',
                'https://www.googleapis.com/auth/calendar.readonly',
            ],
            // Automatically generate Google Meet link when creating an event
            'auto_create_meet' => env('GOOGLE_CALENDAR_AUTO_MEET', true),
            'connect_timeout' => (int) env('GOOGLE_CALENDAR_CONNECT_TIMEOUT', 5),
            'timeout' => (int) env('GOOGLE_CALENDAR_TIMEOUT', 10),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Admin Calendar Widget Display
    |--------------------------------------------------------------------------
    */
    'calendar_widget' => [
        'slot_min_time' => '00:00:00',
        'slot_max_time' => '24:00:00',
        'scroll_time' => '08:00:00',
    ],

    /*
    |--------------------------------------------------------------------------
    | Notifications
    |--------------------------------------------------------------------------
    */
    'notifications' => [
        'enabled' => env('APPOINTMENTS_NOTIFICATIONS_ENABLED', true),
        'notify_customer' => true,
        'notify_host' => true,
        'host_channels' => ['mail', 'database'],
    ],

    /*
    |--------------------------------------------------------------------------
    | REST API Settings
    |--------------------------------------------------------------------------
    */
    'api' => [
        // Set to true to require Sanctum authentication even on POST /api/v1/appointments/{slug}/book
        'require_auth_for_booking' => env('APPOINTMENTS_API_REQUIRE_AUTH', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Ecosystem Integrations
    |--------------------------------------------------------------------------
    */
    'integrations' => [
        'auto_sync_crm_lead' => true,
    ],
];
