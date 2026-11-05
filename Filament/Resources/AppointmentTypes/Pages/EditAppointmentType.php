<?php

namespace Modules\Appointments\Filament\Resources\AppointmentTypes\Pages;

use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Modules\Appointments\Filament\Resources\AppointmentTypes\AppointmentTypeResource;

class EditAppointmentType extends EditRecord
{
    protected static string $resource = AppointmentTypeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
