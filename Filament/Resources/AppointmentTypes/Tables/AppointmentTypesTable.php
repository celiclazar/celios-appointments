<?php

namespace Modules\Appointments\Filament\Resources\AppointmentTypes\Tables;

use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\ColorColumn;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Modules\Appointments\Models\AppointmentType;

class AppointmentTypesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                ColorColumn::make('color')
                    ->label('')
                    ->width('30px'),

                TextColumn::make('title')
                    ->label(__('appointments.title'))
                    ->formatStateUsing(fn ($record) => $record->displayTitle())
                    ->weight('bold')
                    ->searchable(),

                TextColumn::make('duration_minutes')
                    ->label(__('appointments.duration'))
                    ->formatStateUsing(fn ($state) => "{$state} min")
                    ->sortable(),

                TextColumn::make('price')
                    ->label(__('appointments.price'))
                    ->formatStateUsing(fn ($record) => $record->formatted_price ?: __('appointments.free'))
                    ->badge()
                    ->color(fn ($record) => $record->price > 0 ? 'success' : 'gray'),

                TextColumn::make('location_type')
                    ->label(__('appointments.location'))
                    ->badge()
                    ->formatStateUsing(fn ($state) => match ($state) {
                        'virtual_google_meet' => 'Google Meet',
                        'virtual_zoom' => 'Zoom',
                        'phone' => 'Phone',
                        default => 'In Person',
                    }),

                TextColumn::make('capacity')
                    ->label(__('appointments.capacity'))
                    ->sortable(),

                IconColumn::make('is_active')
                    ->label(__('appointments.active'))
                    ->boolean(),
            ])
            ->actions([
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
