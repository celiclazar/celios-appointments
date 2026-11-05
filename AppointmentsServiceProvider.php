<?php

namespace Modules\Appointments;

use Illuminate\Support\ServiceProvider;
use Modules\Appointments\Contracts\CalendarDriverInterface;
use Modules\Appointments\Drivers\GoogleCalendarDriver;
use Modules\Appointments\Drivers\IcsDriver;
use Modules\Appointments\Services\AvailabilityService;
use Modules\Appointments\Services\BookingService;
use Modules\Appointments\Services\CalendarSyncManager;

class AppointmentsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/Config/appointments.php', 'appointments');

        $this->app->singleton(AvailabilityService::class, function ($app) {
            return new AvailabilityService();
        });

        $this->app->singleton(BookingService::class, function ($app) {
            return new BookingService(
                $app->make(AvailabilityService::class),
                $app->make(CalendarSyncManager::class)
            );
        });

        $this->app->singleton(CalendarSyncManager::class, function ($app) {
            return new CalendarSyncManager($app);
        });

        $this->app->alias(BookingService::class, 'appointments');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/Config/appointments.php' => config_path('appointments.php'),
            ], 'appointments-config');
        }

        $this->loadMigrationsFrom(__DIR__ . '/Database/Migrations');

        if (file_exists(__DIR__ . '/Resources/lang')) {
            $this->loadTranslationsFrom(__DIR__ . '/Resources/lang', 'appointments');
            $this->loadJsonTranslationsFrom(__DIR__ . '/Resources/lang');
            if (method_exists($this->app['translator']->getLoader(), 'addPath')) {
                $this->app['translator']->getLoader()->addPath(__DIR__ . '/Resources/lang');
            }
        }

        if (file_exists(__DIR__ . '/Resources/views')) {
            $this->loadViewsFrom(__DIR__ . '/Resources/views', 'appointments');
        }

        if (file_exists(__DIR__ . '/Routes/web.php')) {
            $this->loadRoutesFrom(__DIR__ . '/Routes/web.php');
        }

        if (file_exists(__DIR__ . '/Routes/api.php')) {
            $this->loadRoutesFrom(__DIR__ . '/Routes/api.php');
        }

        \Illuminate\Support\Facades\Gate::policy(\Modules\Appointments\Models\Appointment::class, \Modules\Appointments\Policies\AppointmentPolicy::class);
        \Illuminate\Support\Facades\Gate::policy(\Modules\Appointments\Models\AppointmentType::class, \Modules\Appointments\Policies\AppointmentTypePolicy::class);
    }
}
