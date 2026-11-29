<?php

namespace Modules\Appointments\Filament\Blocks;

use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Modules\Appointments\Models\AppointmentType;
use Modules\Appointments\Services\AvailabilityService;

class AppointmentBookingBlock
{
    public static function make(): Block
    {
        return Block::make('appointment_booking_block')
            ->label(function (?array $state): string {
                $base = __('appointments.booking_block_title');
                if (! empty($state['appointment_type_id'])) {
                    $type = AppointmentType::find($state['appointment_type_id']);
                    if ($type) {
                        return "{$base}: {$type->displayTitle()}";
                    }
                }

                return $base;
            })
            ->icon('heroicon-o-calendar-days')
            ->schema([
                Grid::make(2)
                    ->schema([
                        Select::make('appointment_type_id')
                            ->label(__('appointments.select_appointment_type'))
                            ->options(function () {
                                return AppointmentType::query()
                                    ->where('is_active', true)
                                    ->get()
                                    ->mapWithKeys(fn (AppointmentType $t) => [$t->id => $t->displayTitle()])
                                    ->all();
                            })
                            ->searchable()
                            ->preload()
                            ->placeholder(__('appointments.all_types_or_picker'))
                            ->helperText(__('appointments.leave_empty_for_all')),

                        Select::make('host_user_id')
                            ->label(__('appointments.host_staff'))
                            ->options(function () {
                                return app(AvailabilityService::class)
                                    ->getEligibleHosts()
                                    ->pluck('name', 'id')
                                    ->all();
                            })
                            ->searchable()
                            ->preload()
                            ->placeholder(__('appointments.unassigned'))
                            ->helperText(__('appointments.leave_empty_for_any_host')),
                    ]),

                Grid::make(2)
                    ->schema([
                        Toggle::make('show_title')
                            ->label(__('appointments.show_title'))
                            ->default(true),

                        Toggle::make('show_description')
                            ->label(__('appointments.show_description'))
                            ->default(true),
                    ]),
            ]);
    }
}
