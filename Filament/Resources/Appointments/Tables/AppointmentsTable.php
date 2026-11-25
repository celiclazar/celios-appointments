<?php

namespace Modules\Appointments\Filament\Resources\Appointments\Tables;

use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\ColorColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Modules\Appointments\Facades\Appointments;
use Modules\Appointments\Models\Appointment;
use Modules\Appointments\Services\CalendarSyncManager;

class AppointmentsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('start_at', 'desc')
            ->columns([
                TextColumn::make('reference_code')
                    ->label(__('appointments.ref'))
                    ->weight('bold')
                    ->searchable()
                    ->copyable(),

                TextColumn::make('appointmentType.title')
                    ->label(__('appointments.appointment_type'))
                    ->formatStateUsing(fn ($record) => $record->appointmentType?->displayTitle() ?: '-')
                    ->badge()
                    ->color(fn ($record) => $record->appointmentType?->color ? 'primary' : 'gray'),

                TextColumn::make('customer_name')
                    ->label(__('appointments.customer'))
                    ->description(fn ($record) => $record->customer_email . ($record->customer_phone ? " • {$record->customer_phone}" : ''))
                    ->searchable(),

                TextColumn::make('hostUser.name')
                    ->label(__('appointments.host_staff'))
                    ->placeholder(__('appointments.unassigned'))
                    ->sortable(),

                TextColumn::make('start_at')
                    ->label(__('appointments.scheduled_time'))
                    ->dateTime('M j, Y • H:i')
                    ->sortable(),

                TextColumn::make('status')
                    ->label(__('appointments.status'))
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        Appointment::STATUS_CONFIRMED => 'success',
                        Appointment::STATUS_PENDING => 'warning',
                        Appointment::STATUS_COMPLETED => 'info',
                        Appointment::STATUS_CANCELLED => 'danger',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn (string $state) => ucfirst(str_replace('_', ' ', $state))),

                TextColumn::make('meeting_url')
                    ->label(__('appointments.meeting'))
                    ->icon('heroicon-m-video-camera')
                    ->color('primary')
                    ->url(fn ($record) => $record->meeting_url, shouldOpenInNewTab: true)
                    ->placeholder('-'),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options([
                        Appointment::STATUS_PENDING => 'Pending',
                        Appointment::STATUS_CONFIRMED => 'Confirmed',
                        Appointment::STATUS_COMPLETED => 'Completed',
                        Appointment::STATUS_CANCELLED => 'Cancelled',
                        Appointment::STATUS_NO_SHOW => 'No Show',
                    ]),

                SelectFilter::make('appointment_type_id')
                    ->label(__('appointments.appointment_type'))
                    ->relationship('appointmentType', 'slug'),

                SelectFilter::make('host_user_id')
                    ->label(__('appointments.host_staff'))
                    ->relationship('hostUser', 'name'),
            ])
            ->actions([
                Action::make('confirm')
                    ->label('Confirm')
                    ->icon('heroicon-o-check')
                    ->color('success')
                    ->visible(fn (Appointment $record) => $record->isPending())
                    ->action(function (Appointment $record) {
                        $record->update(['status' => Appointment::STATUS_CONFIRMED]);
                        app(CalendarSyncManager::class)->syncAppointment($record);
                        Notification::make()->title('Appointment confirmed')->success()->send();
                    }),

                Action::make('cancel')
                    ->label('Cancel')
                    ->icon('heroicon-o-x-mark')
                    ->color('danger')
                    ->visible(fn (Appointment $record) => ! $record->isCancelled() && ! $record->isCompleted())
                    ->form([
                        Textarea::make('reason')
                            ->label('Cancellation Reason')
                            ->required(),
                    ])
                    ->action(function (Appointment $record, array $data) {
                        Appointments::cancelBooking($record, $data['reason'], 'admin');
                        Notification::make()->title('Appointment cancelled')->warning()->send();
                    }),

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
