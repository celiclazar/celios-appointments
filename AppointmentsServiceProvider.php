<?php

namespace Modules\Appointments;

use Celios\Core\Services\ModuleRegistry;
use Celios\Core\Support\Assets\CeliosAssets;
use Filament\Navigation\NavigationGroup;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Appointments\Filament\Blocks\AppointmentBookingBlock;
use Modules\Appointments\Filament\Pages\AppointmentCalendarPage;
use Modules\Appointments\Filament\Pages\MySchedulePage;
use Modules\Appointments\Filament\Resources\Appointments\AppointmentResource;
use Modules\Appointments\Filament\Resources\AppointmentTypes\AppointmentTypeResource;
use Modules\Appointments\Models\Appointment;
use Modules\Appointments\Models\AppointmentType;
use Modules\Appointments\Policies\AppointmentPolicy;
use Modules\Appointments\Policies\AppointmentTypePolicy;
use Modules\Appointments\Rendering\AppointmentBookingBlockRenderer;
use Modules\Appointments\Services\AvailabilityService;
use Modules\Appointments\Services\BookingService;
use Modules\Appointments\Services\CalendarSyncManager;
use Saade\FilamentFullCalendar\FilamentFullCalendarPlugin;

class AppointmentsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/Config/appointments.php', 'appointments');

        $this->app->singleton(AvailabilityService::class, function () {
            return new AvailabilityService;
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
                __DIR__.'/Config/appointments.php' => config_path('appointments.php'),
            ], 'appointments-config');

            $this->registerAssets();
        }

        $this->loadMigrationsFrom(__DIR__.'/Database/Migrations');

        if (file_exists(__DIR__.'/Resources/lang')) {
            $this->loadTranslationsFrom(__DIR__.'/Resources/lang', 'appointments');
            $this->loadJsonTranslationsFrom(__DIR__.'/Resources/lang');
            if (method_exists($this->app['translator']->getLoader(), 'addPath')) {
                $this->app['translator']->getLoader()->addPath(__DIR__.'/Resources/lang');
            }
        }

        if (file_exists(__DIR__.'/Resources/views')) {
            $this->loadViewsFrom(__DIR__.'/Resources/views', 'appointments');
            $this->app['view']->addLocation(__DIR__.'/Resources/views');
        }

        if (file_exists(__DIR__.'/Routes/web.php')) {
            $this->loadRoutesFrom(__DIR__.'/Routes/web.php');
        }

        if (file_exists(__DIR__.'/Routes/api.php')) {
            Route::prefix('api')
                ->middleware('api')
                ->group(__DIR__.'/Routes/api.php');
        }

        Gate::policy(Appointment::class, AppointmentPolicy::class);
        Gate::policy(AppointmentType::class, AppointmentTypePolicy::class);

        $this->registerWithCore();
    }

    protected function registerWithCore(): void
    {
        if (! class_exists(ModuleRegistry::class)) {
            return;
        }

        ModuleRegistry::registerNamespace('appointments', 'Modules\\Appointments\\');
        ModuleRegistry::registerModule('appointments', [
            'name' => 'Appointments & Bookings',
            'description' => 'Schedule appointments, manage availability, calendar preview, and sync with Google Calendar.',
            'icon' => 'heroicon-o-calendar-days',
            'resources' => [
                AppointmentResource::class,
                AppointmentTypeResource::class,
            ],
            'pages' => [
                AppointmentCalendarPage::class,
                MySchedulePage::class,
            ],
            'blocks' => [
                AppointmentBookingBlock::class,
            ],
        ]);

        ModuleRegistry::registerBlock(
            'appointments',
            'appointment_booking_block',
            fn () => AppointmentBookingBlock::make()
        );

        ModuleRegistry::registerBlockRenderer(
            'appointment_booking_block',
            AppointmentBookingBlockRenderer::class
        );

        ModuleRegistry::registerNavigationGroup(
            'appointments',
            fn () => NavigationGroup::make(fn () => __('sidebar.group_appointments'))
                ->icon('heroicon-o-calendar-days')
                ->collapsed()
        );

        if (class_exists(FilamentFullCalendarPlugin::class)) {
            ModuleRegistry::registerPanelPlugin(
                'filament-fullcalendar',
                fn () => FilamentFullCalendarPlugin::make()
                    ->selectable()
                    ->editable()
            );
        }
    }

    protected function registerAssets(): void
    {
        if (! class_exists(CeliosAssets::class) || ! $this->app->bound(CeliosAssets::class)) {
            return;
        }

        $assets = $this->app->make(CeliosAssets::class);

        if ($css = CeliosAssets::vendorPath('saade/filament-fullcalendar', 'resources/css/filament-fullcalendar.css')) {
            $assets->adminStyle($css, 15);
        }

        if ($views = CeliosAssets::vendorPath('saade/filament-fullcalendar', 'resources/views/**/*.blade.php')) {
            $assets->adminSource($views);
        }

        $assets->adminStyle(__DIR__.'/Resources/css/appointments-admin.css', 110);
    }
}
