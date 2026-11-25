<?php

namespace Modules\Appointments\Filament\Pages;

use BackedEnum;
use Celios\Core\Filament\Traits\HasModuleToggle;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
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

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-clock';

    protected static ?int $navigationSort = 4;

    public ?array $data = [];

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
                ->label(__('appointments.copy_weekdays') ?? 'Copy Monday Hours to Weekdays')
                ->icon('heroicon-o-document-duplicate')
                ->color('primary')
                ->outlined()
                ->action('copyMondayToWeekdays'),

            Action::make('calendar')
                ->label(__('appointments.calendar_preview') ?? 'Calendar Preview')
                ->icon('heroicon-o-calendar')
                ->color('gray')
                ->outlined()
                ->url(AppointmentCalendarPage::getUrl()),

            Action::make('appointments')
                ->label(__('appointments.appointments') ?? 'All Appointments')
                ->icon('heroicon-o-list-bullet')
                ->color('gray')
                ->outlined()
                ->url(AppointmentResource::getUrl('index')),
        ];
    }

    public function mount(): void
    {
        $userId = auth()->id();
        $schedule = AppointmentSchedule::with(['periods', 'overrides'])
            ->where('user_id', $userId)
            ->first();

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
                    'start_time' => $period ? substr($period->start_time, 0, 5) : '09:00',
                    'end_time' => $period ? substr($period->end_time, 0, 5) : '17:00',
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
            'date' => $o->date->format('Y-m-d'),
            'is_unavailable' => $o->is_unavailable,
            'reason' => $o->reason,
        ])->toArray() : [];

        $timezone = $schedule?->timezone ?: config('app.timezone', 'UTC');

        $this->form->fill([
            'timezone' => $timezone,
            'days' => $daysData,
            'overrides' => $overridesData,
        ]);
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
            ->title(__('appointments.all_weekdays_copied') ?? 'Monday hours copied to all weekdays.')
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
                        ->visible(fn ($get) => (bool) $get("days.{$dayNum}.is_enabled"))
                        ->columnSpan(['default' => 6, 'sm' => 4])
                        ->required(fn ($get) => (bool) $get("days.{$dayNum}.is_enabled")),

                    Placeholder::make("days.{$dayNum}.unavailable_badge")
                        ->label('')
                        ->content(new HtmlString('<span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-medium bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400"><span class="h-1.5 w-1.5 rounded-full bg-gray-400"></span>'.(__('appointments.unavailable_day_off') ?? 'Unavailable (Day Off)').'</span>'))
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
                            ->label(__('appointments.copy_weekdays') ?? 'Apply Mon to Weekdays')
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
                                DatePicker::make('date')
                                    ->label(__('appointments.date'))
                                    ->required(),

                                Toggle::make('is_unavailable')
                                    ->label(__('appointments.is_holiday'))
                                    ->default(true),

                                TextInput::make('reason')
                                    ->label(__('appointments.reason'))
                                    ->placeholder('e.g. National Holiday, Vacation'),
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

            // Re-sync periods
            $schedule->periods()->delete();
            foreach ($state['days'] ?? [] as $dayNum => $dayData) {
                if (! empty($dayData['is_enabled'])) {
                    AppointmentSchedulePeriod::create([
                        'schedule_id' => $schedule->id,
                        'day_of_week' => (int) $dayNum,
                        'start_time' => $dayData['start_time'] ?? '09:00',
                        'end_time' => $dayData['end_time'] ?? '17:00',
                    ]);
                }
            }

            // Re-sync overrides
            $schedule->overrides()->delete();
            foreach ($state['overrides'] ?? [] as $override) {
                if (! empty($override['date'])) {
                    AppointmentScheduleOverride::create([
                        'schedule_id' => $schedule->id,
                        'date' => $override['date'],
                        'is_unavailable' => (bool) ($override['is_unavailable'] ?? true),
                        'reason' => $override['reason'] ?? null,
                    ]);
                }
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
