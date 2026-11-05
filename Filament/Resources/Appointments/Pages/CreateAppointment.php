<?php

namespace Modules\Appointments\Filament\Resources\Appointments\Pages;

use Filament\Resources\Pages\CreateRecord;
use Modules\Appointments\Filament\Resources\Appointments\AppointmentResource;
use Modules\Appointments\Services\CalendarSyncManager;

class CreateAppointment extends CreateRecord
{
    protected static string $resource = AppointmentResource::class;

    protected function afterCreate(): void
    {
        // Push to Google Calendar if confirmed
        if ($this->record->isConfirmed()) {
            app(CalendarSyncManager::class)->syncAppointment($this->record);
        }
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
