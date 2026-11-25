<?php

namespace Modules\Appointments\Filament\Pages;

use BackedEnum;
use Celios\Core\Filament\Traits\HasModuleToggle;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Modules\Appointments\Drivers\GoogleCalendarDriver;
use Modules\Appointments\Filament\Widgets\AppointmentCalendarWidget;
use Modules\Appointments\Models\AppointmentCalendarConnection;

class AppointmentCalendarPage extends Page
{
    use HasModuleToggle;

    public const MODULE_KEY = 'appointments';

    protected static ?string $slug = 'appointments/calendar';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-calendar-days';

    protected static ?int $navigationSort = 1;

    public function mount(): void
    {
        $userId = auth()->id();
        if (! $userId) {
            return;
        }

        $connection = AppointmentCalendarConnection::where('user_id', $userId)
            ->where('provider', 'google')
            ->first();

        if (! $connection) {
            return;
        }

        if (! $connection->needsReauthorization() && $connection->isExpired()) {
            app(GoogleCalendarDriver::class)->verifyConnection((int) $userId);
            $connection->refresh();
        }

        if ($connection->needsReauthorization()) {
            Notification::make()
                ->title(__('appointments.google_reconnect_required'))
                ->body(__('appointments.google_token_expired_notice'))
                ->warning()
                ->persistent()
                ->actions([
                    Action::make('reconnectGoogle')
                        ->label(__('appointments.google_reconnect'))
                        ->url(route('appointments.google.redirect')),
                ])
                ->send();
        }
    }

    public static function getNavigationGroup(): ?string
    {
        return __('sidebar.group_appointments');
    }

    public static function getNavigationLabel(): string
    {
        return __('appointments.calendar_preview');
    }

    public function getHeading(): string
    {
        return __('appointments.calendar_preview');
    }

    public function getHeaderWidgetsColumns(): int | array
    {
        return 1;
    }

    protected function getHeaderWidgets(): array
    {
        return [
            AppointmentCalendarWidget::class,
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            \Filament\Actions\Action::make('createAppointment')
                ->label(__('appointments.new_appointment') ?? 'New Appointment')
                ->icon('heroicon-o-plus')
                ->color('primary')
                ->url(\Modules\Appointments\Filament\Resources\Appointments\AppointmentResource::getUrl('create')),

            \Filament\Actions\Action::make('mySchedule')
                ->label(__('appointments.my_schedule') ?? 'My Schedule')
                ->icon('heroicon-o-clock')
                ->color('gray')
                ->outlined()
                ->url(\Modules\Appointments\Filament\Pages\MySchedulePage::getUrl()),

            \Filament\Actions\Action::make('listAppointments')
                ->label(__('appointments.appointments') ?? 'All Appointments')
                ->icon('heroicon-o-list-bullet')
                ->color('gray')
                ->outlined()
                ->url(\Modules\Appointments\Filament\Resources\Appointments\AppointmentResource::getUrl('index')),
        ];
    }
}
