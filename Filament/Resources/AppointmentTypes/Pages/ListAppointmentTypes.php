<?php

namespace Modules\Appointments\Filament\Resources\AppointmentTypes\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Modules\Appointments\Filament\Resources\AppointmentTypes\AppointmentTypeResource;

class ListAppointmentTypes extends ListRecords
{
    protected static string $resource = AppointmentTypeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
