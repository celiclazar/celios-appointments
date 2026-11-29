<?php

namespace Modules\Appointments\Filament\Resources\AppointmentTypes\Pages;

use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Modules\Appointments\Filament\Resources\AppointmentTypes\AppointmentTypeResource;
use Modules\Appointments\Models\AppointmentType;

class EditAppointmentType extends EditRecord
{
    protected static string $resource = AppointmentTypeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->before(function (DeleteAction $action, AppointmentType $record): void {
                    if ($record->appointments()->exists()) {
                        Notification::make()
                            ->title(__('appointments.cannot_delete_type_with_bookings'))
                            ->danger()
                            ->send();

                        $action->halt();
                    }
                }),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
