<?php

namespace Modules\Appointments\Filament\Resources\Appointments\Pages;

use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Modules\Appointments\Filament\Resources\Appointments\AppointmentResource;
use Modules\Appointments\Models\Appointment;
use Modules\Appointments\Services\CalendarSyncManager;

class EditAppointment extends EditRecord
{
    protected static string $resource = AppointmentResource::class;

    protected ?int $originalHostUserId = null;

    protected ?string $originalExternalEventId = null;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    protected function beforeSave(): void
    {
        /** @var Appointment $record */
        $record = $this->getRecord();
        $this->originalHostUserId = $record->host_user_id;
        $this->originalExternalEventId = $record->external_event_id;
    }

    protected function afterSave(): void
    {
        /** @var Appointment $record */
        $record = $this->getRecord();
        $syncManager = app(CalendarSyncManager::class);

        // If host changed on a previously synced appointment, remove from the old host's calendar first
        if (
            $this->originalHostUserId
            && $this->originalExternalEventId
            && $this->originalHostUserId !== $record->host_user_id
        ) {
            /** @var Appointment $oldSnapshot */
            $oldSnapshot = $record->replicate();
            $oldSnapshot->exists = false;
            $oldSnapshot->host_user_id = $this->originalHostUserId;
            $oldSnapshot->external_event_id = $this->originalExternalEventId;

            $syncManager->removeAppointment($oldSnapshot);

            $record->updateQuietly([
                'external_event_id' => null,
                'external_calendar_type' => null,
            ]);
        }

        if ($record->isCancelled()) {
            $syncManager->removeAppointment($record);

            return;
        }

        // Sync or update on Google Calendar when confirmed
        if ($record->isConfirmed()) {
            $syncManager->syncAppointment($record);
        }
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
