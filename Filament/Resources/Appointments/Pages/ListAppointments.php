<?php

namespace Modules\Appointments\Filament\Resources\Appointments\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use Modules\Appointments\Filament\Resources\Appointments\AppointmentResource;
use Modules\Appointments\Models\Appointment;

class ListAppointments extends ListRecords
{
    protected static string $resource = AppointmentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }

    public function getTabs(): array
    {
        $pendingCount = Appointment::where('status', Appointment::STATUS_PENDING)->count();

        return [
            'upcoming' => Tab::make(__('appointments.tab_upcoming'))
                ->modifyQueryUsing(fn (Builder $query) => $query->where('start_at', '>=', now())->where('status', '!=', Appointment::STATUS_CANCELLED)),

            'pending' => Tab::make(__('appointments.tab_pending'))
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', Appointment::STATUS_PENDING))
                ->badge($pendingCount > 0 ? (string) $pendingCount : null)
                ->badgeColor('warning'),

            'today' => Tab::make(__('appointments.tab_today'))
                ->modifyQueryUsing(fn (Builder $query) => $query->whereDate('start_at', today())),

            'all' => Tab::make(__('appointments.tab_all')),
        ];
    }
}
