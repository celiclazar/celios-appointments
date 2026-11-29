<?php

namespace Modules\Appointments\Filament\Resources\AppointmentTypes\Tables;

use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\ColorColumn;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Modules\Appointments\Models\AppointmentType;

class AppointmentTypesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->withCount('appointments'))
            ->columns([
                ColorColumn::make('color')
                    ->label('')
                    ->width('30px'),

                TextColumn::make('title')
                    ->label(__('appointments.title'))
                    ->formatStateUsing(fn (AppointmentType $record) => $record->displayTitle())
                    ->weight('bold')
                    ->searchable(),

                TextColumn::make('duration_minutes')
                    ->label(__('appointments.duration'))
                    ->formatStateUsing(fn ($state) => "{$state} min")
                    ->sortable(),

                TextColumn::make('price')
                    ->label(__('appointments.price'))
                    ->formatStateUsing(fn (AppointmentType $record) => $record->formatted_price ?: __('appointments.free'))
                    ->badge()
                    ->color(fn (AppointmentType $record) => $record->price > 0 ? 'success' : 'gray'),

                TextColumn::make('location_type')
                    ->label(__('appointments.location'))
                    ->badge()
                    ->formatStateUsing(fn ($state) => match ($state) {
                        'virtual_google_meet' => 'Google Meet',
                        'virtual_zoom' => 'Zoom',
                        'phone' => __('appointments.location_phone'),
                        'custom' => __('appointments.location_custom'),
                        default => __('appointments.location_in_person'),
                    }),

                TextColumn::make('capacity')
                    ->label(__('appointments.capacity'))
                    ->sortable(),

                TextColumn::make('appointments_count')
                    ->label(__('appointments.appointments'))
                    ->badge()
                    ->color('gray')
                    ->sortable(),

                IconColumn::make('is_active')
                    ->label(__('appointments.active'))
                    ->boolean(),
            ])
            ->recordActions([
                EditAction::make(),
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
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->before(function (DeleteBulkAction $action, Collection $records): void {
                            $hasLinked = $records->contains(fn ($type): bool => $type instanceof AppointmentType && $type->appointments()->exists());
                            if ($hasLinked) {
                                Notification::make()
                                    ->title(__('appointments.cannot_delete_type_with_bookings'))
                                    ->danger()
                                    ->send();

                                $action->halt();
                            }
                        }),
                ]),
            ]);
    }
}
