<?php

namespace Modules\Appointments\Filament\Pages;

use BackedEnum;
use Celios\Core\Filament\Traits\HasModuleToggle;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Modules\Appointments\Drivers\GoogleCalendarDriver;
use Modules\Appointments\Filament\Resources\Appointments\AppointmentResource;
use Modules\Appointments\Models\AppointmentCalendarConnection;
use Modules\Appointments\Models\AppointmentSchedule;
use Modules\Appointments\Models\AppointmentScheduleOverride;
use Modules\Appointments\Models\AppointmentSchedulePeriod;

/**
 * @property-read Schema $form
 */
class MySchedulePage extends Page
{
    use HasModuleToggle;

    public const MODULE_KEY = 'appointments';

    protected string $view = 'appointments::my-schedule-page';

    protected static ?string $slug = 'appointments/my-schedule';

    protected static string|BackedEnum|null $navigationIcon = null;

    protected static ?int $navigationSort = 4;

    public ?array $data = [];

    public string $googleSyncMode = AppointmentCalendarConnection::SYNC_MODE_TWO_WAY;

    public static function getNavigationGroup(): ?string
    {
        return __('sidebar.group_appointments');
    }

    public static function getNavigationLabel(): string
    {
        return __('appointments.my_schedule');
    }

    public function getHeading(): string
    {
        return __('appointments.my_schedule_heading');
    }

    public function getHeaderActions(): array
    {
        return [
            Action::make('copyToWeekdays')
                ->label(__('appointments.copy_weekdays'))
                ->icon('heroicon-o-document-duplicate')
                ->color('primary')
                ->outlined()
                ->action('copyMondayToWeekdays'),

            Action::make('calendar')
                ->label(__('appointments.calendar_preview'))
                ->icon('heroicon-o-calendar')
                ->color('gray')
                ->outlined()
                ->visible(fn () => AppointmentCalendarPage::canAccess())
                ->url(AppointmentCalendarPage::getUrl()),

            Action::make('appointments')
                ->label(__('appointments.appointments'))
                ->icon('heroicon-o-list-bullet')
                ->color('gray')
                ->outlined()
                ->visible(fn () => AppointmentResource::canViewAny())
                ->url(AppointmentResource::getUrl('index')),
        ];
    }

    public function mount(): void
    {
        $userId = auth()->id();
        $schedule = AppointmentSchedule::with(['periods', 'overrides'])
            ->where('user_id', $userId)
            ->first();

        $connection = AppointmentCalendarConnection::where('user_id', $userId)
            ->where('provider', 'google')
            ->first();

        if ($connection && filled($connection->sync_mode)) {
            $this->googleSyncMode = $connection->sync_mode;
        }

        $daysConfig = [
            1 => true,
            2 => true,
            3 => true,
            4 => true,
            5 => true,
            6 => false,
            0 => false,
        ];

        $daysData = [];
        foreach ($daysConfig as $dayNum => $defaultEnabled) {
            if ($schedule) {
                $period = $schedule->periods->firstWhere('day_of_week', $dayNum);
                $daysData[$dayNum] = [
                    'is_enabled' => (bool) $period,
                    'start_time' => $period ? substr((string) $period->start_time, 0, 5) : '09:00',
                    'end_time' => $period ? substr((string) $period->end_time, 0, 5) : '17:00',
                ];
            } else {
                $daysData[$dayNum] = [
                    'is_enabled' => $defaultEnabled,
                    'start_time' => '09:00',
                    'end_time' => '17:00',
                ];
            }
        }

        $overridesData = $schedule ? $schedule->overrides->map(fn ($o) => [
            'id' => $o->id,
            'date' => $o->date->format('Y-m-d'),
            'is_unavailable' => (bool) $o->is_unavailable,
            'custom_periods' => is_array($o->custom_periods) ? $o->custom_periods : [],
            'reason' => $o->reason,
        ])->toArray() : [];

        $timezone = $schedule?->getEffectiveTimezone() ?: config('app.timezone', 'UTC');

        $this->form->fill([
            'timezone' => $timezone,
            'days' => $daysData,
            'overrides' => $overridesData,
        ]);
    }

    public function updateGoogleSyncMode(): void
    {
        $userId = auth()->id();
        if (! $userId) {
            return;
        }

        if (! array_key_exists($this->googleSyncMode, AppointmentCalendarConnection::syncModes())) {
            return;
        }

        AppointmentCalendarConnection::where('user_id', $userId)
            ->where('provider', 'google')
            ->update(['sync_mode' => $this->googleSyncMode]);

        Notification::make()
            ->title(__('appointments.sync_mode_updated'))
            ->success()
            ->send();
    }

    public function copyMondayToWeekdays(): void
    {
        $state = $this->form->getState();
        $monData = $state['days'][1] ?? null;

        if (! $monData) {
            return;
        }

        foreach ([2, 3, 4, 5] as $dayNum) {
            $state['days'][$dayNum] = [
                'is_enabled' => $monData['is_enabled'] ?? true,
                'start_time' => $monData['start_time'] ?? '09:00',
                'end_time' => $monData['end_time'] ?? '17:00',
            ];
        }

        $this->form->fill($state);

        Notification::make()
            ->title(__('appointments.all_weekdays_copied'))
            ->success()
            ->send();
    }

    public function form(Schema $schema): Schema
    {
        $daysConfig = [
            1 => __('appointments.day_monday'),
            2 => __('appointments.day_tuesday'),
            3 => __('appointments.day_wednesday'),
            4 => __('appointments.day_thursday'),
            5 => __('appointments.day_friday'),
            6 => __('appointments.day_saturday'),
            0 => __('appointments.day_sunday'),
        ];

        $dayRows = [];
        foreach ($daysConfig as $dayNum => $dayName) {
            $dayRows[] = Grid::make(12)
                ->extraAttributes(['class' => 'items-center py-2.5 border-b border-gray-100 dark:border-gray-800 last:border-b-0'])
                ->schema([
                    Toggle::make("days.{$dayNum}.is_enabled")
                        ->label($dayName)
                        ->inline(false)
                        ->live()
                        ->columnSpan(['default' => 12, 'sm' => 4]),

                    TimePicker::make("days.{$dayNum}.start_time")
                        ->label(__('appointments.start_time'))
                        ->seconds(false)
                        ->default('09:00')
                        ->visible(fn ($get) => (bool) $get("days.{$dayNum}.is_enabled"))
                        ->columnSpan(['default' => 6, 'sm' => 4])
                        ->required(fn ($get) => (bool) $get("days.{$dayNum}.is_enabled")),

                    TimePicker::make("days.{$dayNum}.end_time")
                        ->label(__('appointments.end_time'))
                        ->seconds(false)
                        ->default('17:00')
                        ->after("days.{$dayNum}.start_time")
                        ->visible(fn ($get) => (bool) $get("days.{$dayNum}.is_enabled"))
                        ->columnSpan(['default' => 6, 'sm' => 4])
                        ->required(fn ($get) => (bool) $get("days.{$dayNum}.is_enabled")),

                    Placeholder::make("days.{$dayNum}.unavailable_badge")
                        ->label('')
                        ->content(new HtmlString('<span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-medium bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400"><span class="h-1.5 w-1.5 rounded-full bg-gray-400"></span>'.e(__('appointments.unavailable_day_off')).'</span>'))
                        ->visible(fn ($get) => ! (bool) $get("days.{$dayNum}.is_enabled"))
                        ->columnSpan(['default' => 12, 'sm' => 8]),
                ]);
        }

        return $schema
            ->statePath('data')
            ->components([
                Section::make(__('appointments.weekly_working_hours'))
                    ->description(__('appointments.weekly_working_hours_desc'))
                    ->icon('heroicon-o-clock')
                    ->headerActions([
                        Action::make('copyMon')
                            ->label(__('appointments.copy_weekdays'))
                            ->icon('heroicon-o-document-duplicate')
                            ->color('gray')
                            ->size('sm')
                            ->action('copyMondayToWeekdays'),
                    ])
                    ->schema([
                        Select::make('timezone')
                            ->label(__('appointments.timezone'))
                            ->options(array_combine(timezone_identifiers_list(), timezone_identifiers_list()))
                            ->searchable()
                            ->default(config('app.timezone', 'UTC'))
                            ->required(),

                        Grid::make(1)
                            ->schema($dayRows),
                    ]),

                Section::make(__('appointments.schedule_overrides'))
                    ->description(__('appointments.schedule_overrides_desc'))
                    ->icon('heroicon-o-calendar-days')
                    ->collapsed()
                    ->schema([
                        Repeater::make('overrides')
                            ->label(__('appointments.date_overrides'))
                            ->schema([
                                Hidden::make('id'),

                                DatePicker::make('date')
                                    ->label(__('appointments.date'))
                                    ->required(),

                                Toggle::make('is_unavailable')
                                    ->label(__('appointments.is_holiday'))
                                    ->live()
                                    ->default(true),

                                TextInput::make('reason')
                                    ->label(__('appointments.reason'))
                                    ->placeholder('e.g. National Holiday, Vacation')
                                    ->maxLength(255),

                                Repeater::make('custom_periods')
                                    ->label(__('appointments.custom_hours'))
                                    ->visible(fn ($get) => ! (bool) $get('is_unavailable'))
                                    ->columnSpanFull()
                                    ->columns(2)
                                    ->schema([
                                        TimePicker::make('start')
                                            ->label(__('appointments.start_time'))
                                            ->seconds(false)
                                            ->required(),

                                        TimePicker::make('end')
                                            ->label(__('appointments.end_time'))
                                            ->seconds(false)
                                            ->after('start')
                                            ->required(),
                                    ])
                                    ->addActionLabel(__('appointments.add_period')),
                            ])
                            ->columns(3)
                            ->addActionLabel(__('appointments.add_override')),
                    ]),
            ]);
    }

    public function save(): void
    {
        $state = $this->form->getState();
        $userId = auth()->id();

        DB::transaction(function () use ($userId, $state) {
            $schedule = AppointmentSchedule::updateOrCreate(
                ['user_id' => $userId],
                [
                    'name' => (auth()->user()?->name ?: 'Staff')."'s Schedule",
                    'timezone' => $state['timezone'] ?? config('app.timezone', 'UTC'),
                    'is_active' => true,
                ]
            );

            // Re-sync periods safely (updating primary period per day without destroying extra split shifts unless day is disabled)
            $existingPeriods = $schedule->periods()->get()->groupBy('day_of_week');

            foreach ($state['days'] ?? [] as $dayNum => $dayData) {
                $dayInt = (int) $dayNum;
                $dayExisting = $existingPeriods->get($dayInt, collect());

                if (empty($dayData['is_enabled'])) {
                    $schedule->periods()->where('day_of_week', $dayInt)->delete();

                    continue;
                }

                $startTime = $dayData['start_time'] ?? '09:00';
                $endTime = $dayData['end_time'] ?? '17:00';

                if ($dayExisting->isNotEmpty()) {
                    $first = $dayExisting->first();
                    $first->update([
                        'start_time' => $startTime,
                        'end_time' => $endTime,
                    ]);
                } else {
                    AppointmentSchedulePeriod::create([
                        'schedule_id' => $schedule->id,
                        'day_of_week' => $dayInt,
                        'start_time' => $startTime,
                        'end_time' => $endTime,
                    ]);
                }
            }

            // Re-sync overrides while preserving custom_periods
            $schedule->overrides()->delete();
            foreach ($state['overrides'] ?? [] as $override) {
                if (empty($override['date'])) {
                    continue;
                }

                $isUnavailable = (bool) ($override['is_unavailable'] ?? true);
                $customPeriods = null;
                if (! $isUnavailable && ! empty($override['custom_periods']) && is_array($override['custom_periods'])) {
                    $customPeriods = collect($override['custom_periods'])
                        ->filter(fn ($p) => is_array($p) && ! empty($p['start']) && ! empty($p['end']))
                        ->map(fn ($p) => [
                            'start' => substr((string) $p['start'], 0, 5),
                            'end' => substr((string) $p['end'], 0, 5),
                        ])
                        ->values()
                        ->all();
                }

                AppointmentScheduleOverride::create([
                    'schedule_id' => $schedule->id,
                    'date' => $override['date'],
                    'is_unavailable' => $isUnavailable,
                    'custom_periods' => ! empty($customPeriods) ? $customPeriods : null,
                    'reason' => $override['reason'] ?? null,
                ]);
            }
        });

        Notification::make()
            ->title(__('appointments.schedule_saved_success'))
            ->success()
            ->send();
    }

    public function getGoogleConnection(): ?AppointmentCalendarConnection
    {
        $userId = auth()->id();
        if (! $userId) {
            return null;
        }

        $connection = AppointmentCalendarConnection::where('user_id', $userId)
            ->where('provider', 'google')
            ->first();

        if ($connection && ! $connection->needsReauthorization() && $connection->isExpired()) {
            app(GoogleCalendarDriver::class)->verifyConnection((int) $userId);
            $connection->refresh();
        }

        return $connection;
    }
}
