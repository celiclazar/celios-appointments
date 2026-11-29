<?php

namespace Modules\Appointments\Filament\Resources\Appointments\Schemas;

use Carbon\Carbon;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Modules\Appointments\Models\Appointment;
use Modules\Appointments\Models\AppointmentType;

class AppointmentForm
{
    public static function configure(Schema $schema): Schema
    {
        $syncEndTime = static function (Get $get, Set $set): void {
            $startAt = $get('start_at');
            $typeId = $get('appointment_type_id');
            if (blank($startAt) || blank($typeId)) {
                return;
            }

            $type = AppointmentType::find($typeId);
            if (! $type) {
                return;
            }

            try {
                $duration = max(1, (int) ($type->duration_minutes ?: 30));
                $set('end_at', Carbon::parse($startAt)->addMinutes($duration)->toDateTimeString());
            } catch (\Throwable) {
                // Ignore invalid intermediate input
            }
        };

        return $schema
            ->columns(1)
            ->components([
                Section::make(__('appointments.appointment_details'))
                    ->icon('heroicon-o-calendar')
                    ->schema([
                        Grid::make(3)
                            ->schema([
                                Select::make('appointment_type_id')
                                    ->label(__('appointments.appointment_type'))
                                    ->relationship('appointmentType', 'slug')
                                    ->getOptionLabelFromRecordUsing(fn (AppointmentType $record) => $record->displayTitle())
                                    ->required()
                                    ->live()
                                    ->afterStateUpdated($syncEndTime),

                                Select::make('host_user_id')
                                    ->label(__('appointments.host_staff'))
                                    ->relationship('hostUser', 'name')
                                    ->default(fn () => auth()->id())
                                    ->searchable()
                                    ->preload(),

                                Select::make('status')
                                    ->label(__('appointments.status'))
                                    ->options(Appointment::statuses())
                                    ->default(Appointment::STATUS_CONFIRMED)
                                    ->required(),
                            ]),

                        Grid::make(2)
                            ->schema([
                                DateTimePicker::make('start_at')
                                    ->label(__('appointments.start_time'))
                                    ->live()
                                    ->afterStateUpdated($syncEndTime)
                                    ->required(),

                                DateTimePicker::make('end_at')
                                    ->label(__('appointments.end_time'))
                                    ->after('start_at')
                                    ->required(),
                            ]),

                        TextInput::make('meeting_url')
                            ->label(__('appointments.meeting_link'))
                            ->placeholder('e.g. Google Meet or Zoom link')
                            ->url()
                            ->maxLength(500),
                    ]),

                Section::make(__('appointments.customer_information'))
                    ->icon('heroicon-o-user')
                    ->schema([
                        Grid::make(3)
                            ->schema([
                                TextInput::make('customer_name')
                                    ->label(__('appointments.customer_name'))
                                    ->required()
                                    ->maxLength(255),

                                TextInput::make('customer_email')
                                    ->label(__('appointments.customer_email'))
                                    ->email()
                                    ->required()
                                    ->maxLength(255),

                                TextInput::make('customer_phone')
                                    ->label(__('appointments.customer_phone'))
                                    ->tel()
                                    ->maxLength(50),
                            ]),

                        Select::make('customer_user_id')
                            ->label(__('appointments.registered_user_account'))
                            ->relationship('customerUser', 'name')
                            ->searchable()
                            ->preload(),

                        Textarea::make('customer_notes')
                            ->label(__('appointments.customer_notes'))
                            ->rows(2)
                            ->maxLength(2000),
                    ]),

                Section::make(__('appointments.internal_intake_data'))
                    ->icon('heroicon-o-document-text')
                    ->collapsed()
                    ->schema([
                        Textarea::make('admin_notes')
                            ->label(__('appointments.admin_internal_notes'))
                            ->rows(3)
                            ->maxLength(5000),

                        KeyValue::make('intake_data')
                            ->label(__('appointments.intake_responses')),
                    ]),
            ]);
    }
}
