<?php

namespace Modules\Appointments\Filament\Resources\Appointments\Schemas;

use App\Models\User;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Modules\Appointments\Models\Appointment;
use Modules\Appointments\Models\AppointmentType;

class AppointmentForm
{
    public static function configure(Schema $schema): Schema
    {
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
                                    ->live(),

                                Select::make('host_user_id')
                                    ->label(__('appointments.host_staff'))
                                    ->relationship('hostUser', 'name')
                                    ->default(fn () => auth()->id())
                                    ->searchable()
                                    ->preload(),

                                Select::make('status')
                                    ->label(__('appointments.status'))
                                    ->options([
                                        Appointment::STATUS_PENDING => __('appointments.status_pending'),
                                        Appointment::STATUS_CONFIRMED => __('appointments.status_confirmed'),
                                        Appointment::STATUS_COMPLETED => __('appointments.status_completed'),
                                        Appointment::STATUS_CANCELLED => __('appointments.status_cancelled'),
                                        Appointment::STATUS_NO_SHOW => __('appointments.status_no_show'),
                                    ])
                                    ->default(Appointment::STATUS_CONFIRMED)
                                    ->required(),
                            ]),

                        Grid::make(2)
                            ->schema([
                                DateTimePicker::make('start_at')
                                    ->label(__('appointments.start_time'))
                                    ->required(),

                                DateTimePicker::make('end_at')
                                    ->label(__('appointments.end_time'))
                                    ->required(),
                            ]),

                        TextInput::make('meeting_url')
                            ->label(__('appointments.meeting_link'))
                            ->placeholder('e.g. Google Meet or Zoom link')
                            ->url(),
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
                            ->rows(2),
                    ]),

                Section::make(__('appointments.internal_intake_data'))
                    ->icon('heroicon-o-document-text')
                    ->collapsed()
                    ->schema([
                        Textarea::make('admin_notes')
                            ->label(__('appointments.admin_internal_notes'))
                            ->rows(3),

                        KeyValue::make('intake_data')
                            ->label(__('appointments.intake_responses')),
                    ]),
            ]);
    }
}
