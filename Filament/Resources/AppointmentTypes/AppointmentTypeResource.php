<?php

namespace Modules\Appointments\Filament\Resources\AppointmentTypes;

use BackedEnum;
use Celios\Core\Filament\Traits\HasModuleToggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Modules\Appointments\Filament\Resources\AppointmentTypes\Pages\CreateAppointmentType;
use Modules\Appointments\Filament\Resources\AppointmentTypes\Pages\EditAppointmentType;
use Modules\Appointments\Filament\Resources\AppointmentTypes\Pages\ListAppointmentTypes;
use Modules\Appointments\Filament\Resources\AppointmentTypes\Schemas\AppointmentTypeForm;
use Modules\Appointments\Filament\Resources\AppointmentTypes\Tables\AppointmentTypesTable;
use Modules\Appointments\Models\AppointmentType;

class AppointmentTypeResource extends Resource
{
    use HasModuleToggle;

    public const MODULE_KEY = 'appointments';

    protected static ?string $model = AppointmentType::class;

    protected static ?string $slug = 'appointment-types';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-tag';

    protected static ?int $navigationSort = 3;

    public static function getNavigationGroup(): ?string
    {
        return __('sidebar.group_appointments');
    }

    public static function getNavigationItemActiveRoutePattern(): string | array
    {
        return [
            static::getRouteBaseName() . '.index',
            static::getRouteBaseName() . '.create',
            static::getRouteBaseName() . '.edit',
            static::getRouteBaseName() . '.view',
        ];
    }

    public static function getNavigationLabel(): string
    {
        return __('appointments.appointment_types');
    }

    public static function getModelLabel(): string
    {
        return __('appointments.appointment_type_single');
    }

    public static function getPluralModelLabel(): string
    {
        return __('appointments.appointment_types');
    }

    public static function form(Schema $schema): Schema
    {
        return AppointmentTypeForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return AppointmentTypesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAppointmentTypes::route('/'),
            'create' => CreateAppointmentType::route('/create'),
            'edit' => EditAppointmentType::route('/{record}/edit'),
        ];
    }
}
