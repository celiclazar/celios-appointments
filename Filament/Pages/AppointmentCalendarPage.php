<?php

namespace Modules\Appointments\Filament\Pages;

use BackedEnum;
use Celios\Core\Filament\Traits\HasModuleToggle;
use Filament\Pages\Page;
use Modules\Appointments\Filament\Widgets\AppointmentCalendarWidget;

class AppointmentCalendarPage extends Page
{
    use HasModuleToggle;

    public const MODULE_KEY = 'appointments';

    protected static ?string $slug = 'appointments/calendar';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-calendar-days';

    protected static ?int $navigationSort = 1;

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
