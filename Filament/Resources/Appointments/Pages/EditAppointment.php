<?php

namespace Modules\Appointments\Filament\Resources\Appointments\Pages;

use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Modules\Appointments\Filament\Resources\Appointments\AppointmentResource;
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
        $this->originalHostUserId = $this->record->host_user_id;
        $this->originalExternalEventId = $this->record->external_event_id;
    }

    protected function afterSave(): void
    {
        $syncManager = app(CalendarSyncManager::class);

        // If host changed on a previously synced appointment, remove from the old host's calendar first
        if (
            $this->originalHostUserId
            && $this->originalExternalEventId
            && $this->originalHostUserId !== $this->record->host_user_id
        ) {
            $oldSnapshot = $this->record->replicate();
            $oldSnapshot->exists = false;
            $oldSnapshot->host_user_id = $this->originalHostUserId;
            $oldSnapshot->external_event_id = $this->originalExternalEventId;

            $syncManager->removeAppointment($oldSnapshot);

            $this->record->updateQuietly([
                'external_event_id' => null,
                'external_calendar_type' => null,
            ]);
        }

        if ($this->record->isCancelled()) {
            $syncManager->removeAppointment($this->record);
            return;
        }

        // Sync or update on Google Calendar when confirmed
        if ($this->record->isConfirmed()) {
            $syncManager->syncAppointment($this->record);
        }
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
