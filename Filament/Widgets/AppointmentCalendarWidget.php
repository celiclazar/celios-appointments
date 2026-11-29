<?php

namespace Modules\Appointments\Filament\Widgets;

use Carbon\Carbon;
use Celios\Core\Filament\Traits\HasWidgetToggle;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Support\Colors\Color;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Modules\Appointments\Drivers\GoogleCalendarDriver;
use Modules\Appointments\Filament\Resources\Appointments\AppointmentResource;
use Modules\Appointments\Models\Appointment;
use Modules\Appointments\Models\AppointmentCalendarConnection;
use Modules\Appointments\Services\CalendarSyncManager;
use Saade\FilamentFullCalendar\Data\EventClickInfo;
use Saade\FilamentFullCalendar\Data\EventData;
use Saade\FilamentFullCalendar\Data\EventDropInfo;
use Saade\FilamentFullCalendar\Data\EventInfo;
use Saade\FilamentFullCalendar\Data\EventResizeInfo;
use Saade\FilamentFullCalendar\Data\FetchInfo;
use Saade\FilamentFullCalendar\Toolbar\CalendarTool;
use Saade\FilamentFullCalendar\Widgets\FullCalendarWidget;

class AppointmentCalendarWidget extends FullCalendarWidget
{
    use HasWidgetToggle;

    public const MODULE_KEY = 'appointments';

    public Model|string|null $model = Appointment::class;

    protected ?string $startAttribute = 'start_at';

    protected ?string $endAttribute = 'end_at';

    protected function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $user = auth()->user();

        if (! $user) {
            return $query->whereRaw('1 = 0');
        }

        // Users without global ViewAny:Appointment only see their own hosted appointments
        if (! Gate::forUser($user)->allows('viewAny', Appointment::class)) {
            $query->where('host_user_id', $user->getAuthIdentifier());
        }

        return $query;
    }

    public function fetchEvents(FetchInfo $info): iterable
    {
        $user = auth()->user();
        if (! $user) {
            return [];
        }

        $start = Carbon::parse($info->start);
        $end = Carbon::parse($info->end);

        // Proper overlap query (catches events starting before $start or ending after $end)
        $appointments = $this->getEloquentQuery()
            ->with(['appointmentType', 'hostUser'])
            ->where('start_at', '<', $end)
            ->where('end_at', '>', $start)
            ->where('status', '!=', Appointment::STATUS_CANCELLED)
            ->get();

        $events = $appointments->map(function (Model $record) {
            /** @var Appointment $record */
            $typeTitle = $record->appointmentType?->displayTitle() ?: __('appointments.appointment_single');
            $statusIcon = $record->isPending() ? '⏳ ' : '';
            $hostName = $record->hostUser ? " • {$record->hostUser->name}" : '';
            $title = "{$statusIcon}{$record->customer_name} ({$typeTitle}){$hostName}";

            $color = 'primary';
            if ($record->isPending()) {
                $color = 'warning';
            } elseif ($record->isCompleted()) {
                $color = 'success';
            } elseif ($hex = $record->appointmentType?->color) {
                $color = str_starts_with($hex, '#')
                    ? Color::hex($hex)
                    : $hex;
            }

            $isMutable = $record->isActiveBooking() && Gate::allows('update', $record);

            return EventData::make()
                ->id($record->id)
                ->title($title)
                ->start($record->start_at)
                ->end($record->end_at)
                ->color($color)
                ->extraProperties([
                    'editable' => $isMutable,
                    'startEditable' => $isMutable,
                    'durationEditable' => $isMutable,
                ]);
        })->all();

        // Privacy & performance guard: ONLY fetch external Google Calendar events for the authenticated user
        $syncedEventIds = $appointments->pluck('external_event_id')->filter()->flip()->all();

        try {
            $connection = AppointmentCalendarConnection::query()
                ->where('user_id', $user->getAuthIdentifier())
                ->where('provider', 'google')
                ->with('user')
                ->first();

            if ($connection && $connection->canPull() && $connection->isActive()) {
                /** @var GoogleCalendarDriver $driver */
                $driver = app(GoogleCalendarDriver::class);
                $googleEvents = $driver->getEvents((int) $connection->user_id, $start, $end);
                $userName = $connection->user?->name;
                $userSuffix = $userName ? " ({$userName})" : '';

                foreach ($googleEvents as $gEvent) {
                    if (isset($syncedEventIds[$gEvent['id']])) {
                        continue;
                    }

                    $eventData = EventData::make()
                        ->id('google_'.$gEvent['id'])
                        ->title('📅 '.$gEvent['summary'].$userSuffix)
                        ->start($gEvent['start'])
                        ->end($gEvent['end'])
                        ->allDay($gEvent['allDay'] ?? false)
                        ->color('info')
                        ->extraProperties([
                            'editable' => false,
                            'startEditable' => false,
                            'durationEditable' => false,
                        ]);

                    if (! empty($gEvent['htmlLink']) && preg_match('#^https://#i', (string) $gEvent['htmlLink']) === 1) {
                        $eventData->url($gEvent['htmlLink'], true);
                    }

                    if (! empty($gEvent['description'])) {
                        $eventData->tooltip($gEvent['summary']."\n".Str::limit($gEvent['description'], 120));
                    } else {
                        $eventData->tooltip($gEvent['summary'].$userSuffix.' (Google Calendar)');
                    }

                    $events[] = $eventData;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Failed fetching Google Calendar events for calendar widget: '.$e->getMessage());
        }

        return $events;
    }

    public function config(): array
    {
        return [
            'initialView' => 'timeGridWeek',
            'height' => 'calc(100vh - 14.5rem)',
            'headerToolbar' => [
                'left' => 'prev,next today',
                'center' => 'title',
                'right' => 'dayGridMonth,timeGridWeek,timeGridDay,listWeek zoomOut,zoomFit,zoomIn fullScreen',
            ],
            'slotMinTime' => (string) config('appointments.calendar_widget.slot_min_time', '00:00:00'),
            'slotMaxTime' => (string) config('appointments.calendar_widget.slot_max_time', '24:00:00'),
            'scrollTime' => (string) config('appointments.calendar_widget.scroll_time', '08:00:00'),
            'slotDuration' => '00:30:00',
            'snapDuration' => '00:15:00',
            'slotLabelInterval' => '01:00',
            'allDaySlot' => true,
            'nowIndicator' => true,
            'navLinks' => true,
            'expandRows' => true,
            'editable' => true,
            'selectable' => true,
            'eventTimeFormat' => [
                'hour' => '2-digit',
                'minute' => '2-digit',
                'hour12' => false,
            ],
            'slotLabelFormat' => [
                'hour' => '2-digit',
                'minute' => '2-digit',
                'hour12' => false,
            ],
        ];
    }

    protected function tools(): array
    {
        return [
            CalendarTool::make('zoomOut')
                ->icon(Heroicon::MagnifyingGlassMinus)
                ->label(__('appointments.zoom_out'))
                ->tooltipJsExpression(Js::from(__('appointments.zoom_out').' (-)')->toHtml())
                ->jsHandler(<<<'JS'
                    (function(btn) {
                        let fc = window.Alpine?.raw(calendar) || calendar;
                        if (!fc) return;
                        let view = fc.view?.type || 'timeGridWeek';
                        if (view === 'timeGridDay') {
                            fc.changeView('timeGridWeek');
                            return;
                        }
                        if (view === 'dayGridMonth') return;
                        let durations = ['01:00:00', '00:30:00', '00:15:00', '00:10:00'];
                        let current = fc.getOption('slotDuration') || '00:30:00';
                        let idx = durations.indexOf(current);
                        if (idx === -1) idx = 1;
                        if (idx > 0) {
                            let next = durations[idx - 1];
                            fc.setOption('slotDuration', next);
                            fc.setOption('slotLabelInterval', '01:00');
                        } else if (idx === 0) {
                            fc.changeView('dayGridMonth');
                        }
                    })(this)
                JS),

            CalendarTool::make('zoomFit')
                ->icon(Heroicon::ArrowsPointingIn)
                ->label(__('appointments.zoom_fit'))
                ->tooltipJsExpression(Js::from(__('appointments.zoom_fit'))->toHtml())
                ->jsHandler(<<<'JS'
                    (function(btn) {
                        let fc = window.Alpine?.raw(calendar) || calendar;
                        if (!fc) return;
                        let view = fc.view?.type;
                        if (view !== 'timeGridWeek' && view !== 'timeGridDay') {
                            fc.changeView('timeGridWeek');
                        }
                        fc.setOption('slotDuration', '00:30:00');
                        fc.setOption('slotLabelInterval', '01:00');
                        fc.setOption('height', 'calc(100vh - 14.5rem)');
                        fc.updateSize();
                        fc.scrollToTime?.('08:00:00');
                    })(this)
                JS),

            CalendarTool::make('zoomIn')
                ->icon(Heroicon::MagnifyingGlassPlus)
                ->label(__('appointments.zoom_in'))
                ->tooltipJsExpression(Js::from(__('appointments.zoom_in').' (+)')->toHtml())
                ->jsHandler(<<<'JS'
                    (function(btn) {
                        let fc = window.Alpine?.raw(calendar) || calendar;
                        if (!fc) return;
                        let view = fc.view?.type || 'timeGridWeek';
                        if (view === 'dayGridMonth') {
                            fc.changeView('timeGridWeek');
                            return;
                        }
                        let durations = ['01:00:00', '00:30:00', '00:15:00', '00:10:00'];
                        let current = fc.getOption('slotDuration') || '00:30:00';
                        let idx = durations.indexOf(current);
                        if (idx === -1) idx = 1;
                        if (idx < durations.length - 1) {
                            let next = durations[idx + 1];
                            fc.setOption('slotDuration', next);
                            fc.setOption('slotLabelInterval', (next === '00:15:00' || next === '00:10:00') ? '00:30' : '01:00');
                        } else if (view === 'timeGridWeek') {
                            fc.changeView('timeGridDay');
                        }
                    })(this)
                JS),

            CalendarTool::make('fullScreen')
                ->icon(Heroicon::ArrowsPointingOut)
                ->label(__('appointments.fullscreen'))
                ->tooltipJsExpression(Js::from(__('appointments.fullscreen'))->toHtml())
                ->jsHandler(<<<'JS'
                    (function(btn) {
                        let section = btn.closest('.fi-section') || document.querySelector('.fi-section') || document.documentElement;
                        if (!document.fullscreenElement) {
                            let req = section.requestFullscreen || section.webkitRequestFullscreen || section.msRequestFullscreen;
                            req?.call(section);
                        } else {
                            let exit = document.exitFullscreen || document.webkitExitFullscreen || document.msExitFullscreen;
                            exit?.call(document);
                        }
                    })(this)
                JS),
        ];
    }

    public function jsCallbacks(): array
    {
        return [
            'windowResize' => <<<'JS'
                function(arg) {
                    let isFs = !!document.fullscreenElement;
                    this.setOption('height', isFs ? 'calc(100vh - 5.5rem)' : 'calc(100vh - 14.5rem)');
                }
            JS,
            'viewDidMount' => <<<'JS'
                function(info) {
                    if (info.el && !info.el._celiosWheelAttached) {
                        info.el._celiosWheelAttached = true;
                        info.el.addEventListener('wheel', (e) => {
                            if (e.ctrlKey || e.metaKey) {
                                e.preventDefault();
                                let fc = this;
                                let durations = ['01:00:00', '00:30:00', '00:15:00', '00:10:00'];
                                let current = fc.getOption('slotDuration') || '00:30:00';
                                let idx = durations.indexOf(current);
                                if (idx === -1) idx = 1;
                                if (e.deltaY < 0 && idx < durations.length - 1) {
                                    let next = durations[idx + 1];
                                    fc.setOption('slotDuration', next);
                                    fc.setOption('slotLabelInterval', (next === '00:15:00' || next === '00:10:00') ? '00:30' : '01:00');
                                } else if (e.deltaY > 0 && idx > 0) {
                                    let prev = durations[idx - 1];
                                    fc.setOption('slotDuration', prev);
                                    fc.setOption('slotLabelInterval', '01:00');
                                }
                            }
                        }, { passive: false });
                    }
                }
            JS,
        ];
    }

    protected function headerActions(): array
    {
        return [
            Action::make('createAppointment')
                ->label(__('appointments.new_appointment'))
                ->icon('heroicon-o-plus')
                ->color('primary')
                ->visible(fn () => AppointmentResource::canCreate())
                ->url(AppointmentResource::getUrl('create')),
        ];
    }

    protected function modalActions(): array
    {
        return [
            EditAction::make()
                ->cancelParentActions()
                ->after(function (Appointment $record): void {
                    $syncManager = app(CalendarSyncManager::class);
                    if ($record->isCancelled()) {
                        $syncManager->removeAppointment($record);
                    } elseif ($record->isConfirmed()) {
                        $syncManager->syncAppointment($record);
                    }
                }),

            DeleteAction::make()
                ->cancelParentActions(),
        ];
    }

    public function resolveEventRecordRouteBinding(int|string $key): ?Model
    {
        if (str_starts_with((string) $key, 'google_') || str_starts_with((string) $key, 'external_')) {
            return null;
        }

        return parent::resolveEventRecordRouteBinding($key);
    }

    protected function resolveClickedEventRecord(EventInfo $event): void
    {
        if (str_starts_with((string) $event->id, 'google_') || str_starts_with((string) $event->id, 'external_')) {
            $this->eventRecord = null;

            return;
        }

        parent::resolveClickedEventRecord($event);
    }

    protected function onEventClick(EventClickInfo $info): void
    {
        if (str_starts_with((string) $info->event->id, 'google_') || str_starts_with((string) $info->event->id, 'external_')) {
            return;
        }

        parent::onEventClick($info);
    }

    protected function onEventDrop(EventDropInfo $info): bool
    {
        if (str_starts_with((string) $info->event->id, 'google_') || str_starts_with((string) $info->event->id, 'external_')) {
            return true;
        }

        $record = $this->getEventRecord();
        if (! $record instanceof Appointment || ! $record->isActiveBooking()) {
            Notification::make()
                ->title(__('appointments.cannot_move_inactive_appointment'))
                ->warning()
                ->send();

            return true;
        }

        $reverted = parent::onEventDrop($info);

        if (! $reverted && ! $this->shouldConfirmEventChanges()) {
            $record->refresh();
            if ($record->isConfirmed()) {
                app(CalendarSyncManager::class)->syncAppointment($record);
            }
        }

        return $reverted;
    }

    protected function onEventResize(EventResizeInfo $info): bool
    {
        if (str_starts_with((string) $info->event->id, 'google_') || str_starts_with((string) $info->event->id, 'external_')) {
            return true;
        }

        $record = $this->getEventRecord();
        if (! $record instanceof Appointment || ! $record->isActiveBooking()) {
            Notification::make()
                ->title(__('appointments.cannot_move_inactive_appointment'))
                ->warning()
                ->send();

            return true;
        }

        $reverted = parent::onEventResize($info);

        if (! $reverted && ! $this->shouldConfirmEventChanges()) {
            $record->refresh();
            if ($record->isConfirmed()) {
                app(CalendarSyncManager::class)->syncAppointment($record);
            }
        }

        return $reverted;
    }
}
