<?php

namespace Modules\Appointments\Filament\Pages;

use BackedEnum;
use Celios\Core\Filament\Traits\HasModuleToggle;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Modules\Appointments\Drivers\GoogleCalendarDriver;
use Modules\Appointments\Filament\Resources\Appointments\AppointmentResource;
use Modules\Appointments\Filament\Widgets\AppointmentCalendarWidget;
use Modules\Appointments\Models\AppointmentCalendarConnection;

class AppointmentCalendarPage extends Page
{
    use HasModuleToggle;

    public const MODULE_KEY = 'appointments';

    protected static ?string $slug = 'appointments/calendar';

    protected static string|BackedEnum|null $navigationIcon = null;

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

    public function getHeaderWidgetsColumns(): int|array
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
            Action::make('createAppointment')
                ->label(__('appointments.new_appointment'))
                ->icon('heroicon-o-plus')
                ->color('primary')
                ->visible(fn () => AppointmentResource::canCreate())
                ->url(AppointmentResource::getUrl('create')),

            Action::make('mySchedule')
                ->label(__('appointments.my_schedule'))
                ->icon('heroicon-o-clock')
                ->color('gray')
                ->outlined()
                ->visible(fn () => MySchedulePage::canAccess())
                ->url(MySchedulePage::getUrl()),

            Action::make('listAppointments')
                ->label(__('appointments.appointments'))
                ->icon('heroicon-o-list-bullet')
                ->color('gray')
                ->outlined()
                ->visible(fn () => AppointmentResource::canViewAny())
                ->url(AppointmentResource::getUrl('index')),
        ];
    }
}
