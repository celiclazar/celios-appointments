<?php

namespace Modules\Appointments\Filament\Resources\Appointments\Pages;

use Filament\Resources\Pages\CreateRecord;
use Modules\Appointments\Filament\Resources\Appointments\AppointmentResource;
use Modules\Appointments\Models\Appointment;
use Modules\Appointments\Services\CalendarSyncManager;

class CreateAppointment extends CreateRecord
{
    protected static string $resource = AppointmentResource::class;

    protected function afterCreate(): void
    {
        /** @var Appointment $record */
        $record = $this->getRecord();

        // Push to Google Calendar if confirmed
        if ($record->isConfirmed()) {
            app(CalendarSyncManager::class)->syncAppointment($record);
        }
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
