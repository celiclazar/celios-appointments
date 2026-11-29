<?php

namespace Modules\Appointments\Filament\Resources\Appointments;

use BackedEnum;
use Celios\Core\Filament\Traits\HasModuleToggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Modules\Appointments\Filament\Resources\Appointments\Pages\CreateAppointment;
use Modules\Appointments\Filament\Resources\Appointments\Pages\EditAppointment;
use Modules\Appointments\Filament\Resources\Appointments\Pages\ListAppointments;
use Modules\Appointments\Filament\Resources\Appointments\Schemas\AppointmentForm;
use Modules\Appointments\Filament\Resources\Appointments\Tables\AppointmentsTable;
use Modules\Appointments\Models\Appointment;

class AppointmentResource extends Resource
{
    use HasModuleToggle;

    public const MODULE_KEY = 'appointments';

    protected static ?string $model = Appointment::class;

    protected static ?string $slug = 'appointments';

    protected static string|BackedEnum|null $navigationIcon = null;

    protected static ?int $navigationSort = 2;

    public static function getNavigationGroup(): ?string
    {
        return __('sidebar.group_appointments');
    }

    public static function getNavigationItemActiveRoutePattern(): string|array
    {
        return [
            static::getRouteBaseName().'.index',
            static::getRouteBaseName().'.create',
            static::getRouteBaseName().'.edit',
            static::getRouteBaseName().'.view',
        ];
    }

    public static function getNavigationLabel(): string
    {
        return __('appointments.appointments');
    }

    public static function getModelLabel(): string
    {
        return __('appointments.appointment_single');
    }

    public static function getPluralModelLabel(): string
    {
        return __('appointments.appointments');
    }

    public static function getNavigationBadge(): ?string
    {
        if (! auth()->check() || ! static::canViewAny()) {
            return null;
        }

        try {
            $pending = static::getEloquentQuery()
                ->where('status', Appointment::STATUS_PENDING)
                ->count();

            return $pending > 0 ? (string) $pending : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function form(Schema $schema): Schema
    {
        return AppointmentForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return AppointmentsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAppointments::route('/'),
            'create' => CreateAppointment::route('/create'),
            'edit' => EditAppointment::route('/{record}/edit'),
        ];
    }
}
