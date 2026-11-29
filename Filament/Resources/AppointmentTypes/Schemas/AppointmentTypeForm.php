<?php

namespace Modules\Appointments\Filament\Resources\AppointmentTypes\Schemas;

use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class AppointmentTypeForm
{
    public static function configure(Schema $schema): Schema
    {
        $locales = function_exists('active_locales')
            ? active_locales()
            : ['en' => 'English', 'sr' => 'Serbian', 'it' => 'Italian'];
        $defaultLocale = function_exists('default_locale') ? default_locale() : 'en';

        if (! array_key_exists($defaultLocale, $locales)) {
            $defaultLocale = (string) array_key_first($locales);
        }

        return $schema
            ->columns(1)
            ->components([
                Section::make(__('appointments.general_information'))
                    ->icon('heroicon-o-information-circle')
                    ->schema([
                        Tabs::make('Translations')
                            ->tabs(collect($locales)->map(fn ($name, $code) => Tab::make($name)->schema([
                                TextInput::make("title.{$code}")
                                    ->label(__('appointments.title')." ({$name})")
                                    ->required($code === $defaultLocale)
                                    ->maxLength(255),

                                Textarea::make("description.{$code}")
                                    ->label(__('appointments.description')." ({$name})")
                                    ->rows(3),
                            ]))->all()),

                        Grid::make(3)
                            ->schema([
                                TextInput::make('slug')
                                    ->label(__('appointments.slug'))
                                    ->unique(ignoreRecord: true)
                                    ->maxLength(255)
                                    ->required(),

                                ColorPicker::make('color')
                                    ->label(__('appointments.color'))
                                    ->default('#4474bf')
                                    ->required(),

                                Toggle::make('is_active')
                                    ->label(__('appointments.is_active'))
                                    ->default(true),
                            ]),
                    ]),

                Section::make(__('appointments.timing_buffers'))
                    ->icon('heroicon-o-clock')
                    ->schema([
                        Grid::make(4)
                            ->schema([
                                TextInput::make('duration_minutes')
                                    ->label(__('appointments.duration_minutes'))
                                    ->integer()
                                    ->minValue(1)
                                    ->maxValue(1440)
                                    ->default(30)
                                    ->suffix('min')
                                    ->required(),

                                TextInput::make('slot_step_minutes')
                                    ->label(__('appointments.slot_step_minutes'))
                                    ->integer()
                                    ->minValue(1)
                                    ->maxValue(1440)
                                    ->default(30)
                                    ->suffix('min')
                                    ->required(),

                                TextInput::make('buffer_before_minutes')
                                    ->label(__('appointments.buffer_before'))
                                    ->integer()
                                    ->minValue(0)
                                    ->maxValue(720)
                                    ->default(0)
                                    ->suffix('min'),

                                TextInput::make('buffer_after_minutes')
                                    ->label(__('appointments.buffer_after'))
                                    ->integer()
                                    ->minValue(0)
                                    ->maxValue(720)
                                    ->default(10)
                                    ->suffix('min'),
                            ]),
                    ]),

                Section::make(__('appointments.pricing_location'))
                    ->icon('heroicon-o-banknotes')
                    ->schema([
                        Grid::make(4)
                            ->schema([
                                TextInput::make('price')
                                    ->label(__('appointments.price'))
                                    ->numeric()
                                    ->minValue(0)
                                    ->suffix(fn (Get $get) => strtoupper((string) ($get('currency') ?: 'EUR'))),

                                TextInput::make('currency')
                                    ->label(__('appointments.currency'))
                                    ->default('EUR')
                                    ->live()
                                    ->maxLength(3),

                                TextInput::make('capacity')
                                    ->label(__('appointments.capacity'))
                                    ->integer()
                                    ->minValue(1)
                                    ->maxValue(1000)
                                    ->default(1)
                                    ->helperText(__('appointments.capacity_helper')),

                                Toggle::make('requires_confirmation')
                                    ->label(__('appointments.requires_confirmation'))
                                    ->default(false),
                            ]),

                        Grid::make(2)
                            ->schema([
                                Select::make('location_type')
                                    ->label(__('appointments.location_type'))
                                    ->options([
                                        'in_person' => __('appointments.location_in_person'),
                                        'virtual_google_meet' => 'Google Meet (Auto-generated)',
                                        'virtual_zoom' => 'Zoom',
                                        'phone' => __('appointments.location_phone'),
                                        'custom' => __('appointments.location_custom'),
                                    ])
                                    ->default('in_person')
                                    ->required(),

                                TextInput::make('location_details')
                                    ->label(__('appointments.location_details'))
                                    ->placeholder('Physical address, phone number, or meeting details')
                                    ->maxLength(1000),
                            ]),
                    ]),

                Section::make(__('appointments.booking_rules'))
                    ->icon('heroicon-o-shield-check')
                    ->collapsed()
                    ->schema([
                        Grid::make(3)
                            ->schema([
                                TextInput::make('min_booking_notice_hours')
                                    ->label(__('appointments.min_notice'))
                                    ->integer()
                                    ->minValue(0)
                                    ->default(2)
                                    ->suffix('hours'),

                                TextInput::make('max_booking_ahead_days')
                                    ->label(__('appointments.max_ahead'))
                                    ->integer()
                                    ->minValue(1)
                                    ->maxValue(730)
                                    ->default(60)
                                    ->suffix('days'),

                                TextInput::make('cancellation_cutoff_hours')
                                    ->label(__('appointments.cancellation_cutoff'))
                                    ->integer()
                                    ->minValue(0)
                                    ->default(24)
                                    ->suffix('hours'),
                            ]),
                    ]),

                Section::make(__('appointments.custom_intake_fields'))
                    ->description(__('appointments.custom_intake_fields_desc'))
                    ->icon('heroicon-o-list-bullet')
                    ->collapsed()
                    ->schema([
                        Repeater::make('custom_fields')
                            ->label(__('appointments.fields'))
                            ->schema([
                                TextInput::make('label')
                                    ->label(__('appointments.field_label'))
                                    ->required(),

                                TextInput::make('key')
                                    ->label(__('appointments.field_key'))
                                    ->alphaDash()
                                    ->required(),

                                Select::make('type')
                                    ->label(__('appointments.field_type'))
                                    ->options([
                                        'text' => 'Text',
                                        'textarea' => 'Textarea',
                                        'select' => 'Select Dropdown',
                                        'checkbox' => 'Checkbox',
                                    ])
                                    ->default('text')
                                    ->live()
                                    ->required(),

                                Toggle::make('is_required')
                                    ->label(__('appointments.is_required'))
                                    ->default(false),

                                Textarea::make('options')
                                    ->label(__('appointments.field_options'))
                                    ->helperText(__('appointments.field_options_helper'))
                                    ->rows(3)
                                    ->columnSpanFull()
                                    ->visible(fn (Get $get) => $get('type') === 'select')
                                    ->required(fn (Get $get) => $get('type') === 'select'),
                            ])
                            ->columns(4)
                            ->addActionLabel(__('appointments.add_field')),
                    ]),
            ]);
    }
}
