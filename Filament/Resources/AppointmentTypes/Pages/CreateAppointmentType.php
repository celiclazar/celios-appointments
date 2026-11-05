<?php

namespace Modules\Appointments\Filament\Resources\AppointmentTypes\Pages;

use Filament\Resources\Pages\CreateRecord;
use Modules\Appointments\Filament\Resources\AppointmentTypes\AppointmentTypeResource;

class CreateAppointmentType extends CreateRecord
{
    protected static string $resource = AppointmentTypeResource::class;

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
