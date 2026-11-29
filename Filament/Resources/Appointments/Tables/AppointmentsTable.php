<?php

namespace Modules\Appointments\Filament\Resources\Appointments\Tables;

use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Colors\Color;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;
use Modules\Appointments\Facades\Appointments;
use Modules\Appointments\Models\Appointment;
use Modules\Appointments\Models\AppointmentType;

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
                    ->formatStateUsing(fn (Appointment $record) => $record->appointmentType?->displayTitle() ?: '-')
                    ->badge()
                    ->color(function (Appointment $record): string|array {
                        $hex = $record->appointmentType?->color;
                        if (is_string($hex) && str_starts_with($hex, '#')) {
                            return Color::hex($hex);
                        }

                        return 'gray';
                    }),

                TextColumn::make('customer_name')
                    ->label(__('appointments.customer'))
                    ->description(fn (Appointment $record) => $record->customer_email.($record->customer_phone ? " • {$record->customer_phone}" : ''))
                    ->searchable(['customer_name', 'customer_email', 'customer_phone']),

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
                    ->formatStateUsing(fn (string $state) => Appointment::statuses()[$state] ?? ucfirst(str_replace('_', ' ', $state))),

                TextColumn::make('meeting_url')
                    ->label(__('appointments.meeting'))
                    ->icon('heroicon-m-video-camera')
                    ->color('primary')
                    ->formatStateUsing(fn (?string $state) => filled($state) ? __('appointments.join_meeting') : '-')
                    ->url(
                        fn (Appointment $record): ?string => (filled($record->meeting_url) && preg_match('#^https?://#i', (string) $record->meeting_url) === 1)
                            ? $record->meeting_url
                            : null,
                        shouldOpenInNewTab: true
                    )
                    ->placeholder('-'),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('appointments.status'))
                    ->options(Appointment::statuses()),

                SelectFilter::make('appointment_type_id')
                    ->label(__('appointments.appointment_type'))
                    ->relationship('appointmentType', 'slug')
                    ->getOptionLabelFromRecordUsing(fn (AppointmentType $record) => $record->displayTitle()),

                SelectFilter::make('host_user_id')
                    ->label(__('appointments.host_staff'))
                    ->relationship('hostUser', 'name'),
            ])
            ->recordActions([
                Action::make('confirm')
                    ->label(__('appointments.action_confirm'))
                    ->icon('heroicon-o-check')
                    ->color('success')
                    ->authorize('update')
                    ->visible(fn (Appointment $record) => $record->isPending() && Gate::allows('update', $record))
                    ->requiresConfirmation()
                    ->action(function (Appointment $record) {
                        abort_unless(Gate::allows('update', $record), 403);

                        try {
                            Appointments::confirmBooking($record, 'admin');
                            Notification::make()
                                ->title(__('appointments.appointment_confirmed_notice'))
                                ->success()
                                ->send();
                        } catch (\Throwable $e) {
                            Notification::make()
                                ->title($e->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),

                Action::make('cancel')
                    ->label(__('appointments.action_cancel'))
                    ->icon('heroicon-o-x-mark')
                    ->color('danger')
                    ->authorize('update')
                    ->visible(fn (Appointment $record) => $record->isActiveBooking() && Gate::allows('update', $record))
                    ->schema([
                        Textarea::make('reason')
                            ->label(__('appointments.cancellation_reason'))
                            ->required()
                            ->maxLength(1000),
                    ])
                    ->action(function (Appointment $record, array $data) {
                        abort_unless(Gate::allows('update', $record), 403);

                        try {
                            Appointments::cancelBooking($record, $data['reason'] ?? null, 'admin');
                            Notification::make()
                                ->title(__('appointments.appointment_cancelled_notice'))
                                ->warning()
                                ->send();
                        } catch (\Throwable $e) {
                            Notification::make()
                                ->title($e->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),

                EditAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
