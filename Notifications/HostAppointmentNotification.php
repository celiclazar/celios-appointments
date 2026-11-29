<?php

namespace Modules\Appointments\Notifications;

use Carbon\CarbonInterface;
use Filament\Actions\Action as NotificationAction;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Appointments\Filament\Resources\Appointments\AppointmentResource;
use Modules\Appointments\Models\Appointment;
use Modules\Appointments\Services\AvailabilityService;

class HostAppointmentNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Appointment $appointment,
        public string $eventType = 'booked',
        public ?CarbonInterface $previousStartAt = null
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        $configured = config('appointments.notifications.host_channels', ['mail', 'database']);
        if (! is_array($configured)) {
            return ['mail', 'database'];
        }

        $allowed = array_values(array_intersect($configured, ['mail', 'database']));

        return $allowed !== [] ? $allowed : ['database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $appointment = $this->appointment->loadMissing(['appointmentType', 'hostUser']);
        $typeTitle = $appointment->appointmentType?->displayTitle() ?: __('appointments.appointment_single');

        $availability = app(AvailabilityService::class);
        $schedule = $availability->resolveSchedule($appointment->host_user_id);
        $timezone = $availability->resolveTimezone($schedule);

        $formattedStart = $appointment->start_at
            ? $appointment->start_at->copy()->setTimezone($timezone)->format('M j, Y H:i')." ({$timezone})"
            : '-';

        $subject = match ($this->eventType) {
            'rescheduled' => __('appointments.email_host_rescheduled_subject', ['service' => $typeTitle, 'customer' => $appointment->customer_name]),
            'cancelled' => __('appointments.email_host_cancelled_subject', ['service' => $typeTitle, 'customer' => $appointment->customer_name]),
            default => __('appointments.email_host_booked_subject', ['service' => $typeTitle, 'customer' => $appointment->customer_name]),
        };

        $mail = (new MailMessage)
            ->subject($subject)
            ->greeting(__('appointments.email_greeting', ['name' => $appointment->hostUser?->name ?: __('appointments.host_staff')]))
            ->line('**'.__('appointments.ref').':** '.$appointment->reference_code)
            ->line('**'.__('appointments.appointment_type').':** '.$typeTitle)
            ->line('**'.__('appointments.customer').':** '.$appointment->customer_name.' ('.$appointment->customer_email.')')
            ->line('**'.__('appointments.scheduled_time').':** '.$formattedStart);

        if (filled($appointment->customer_email) && filter_var($appointment->customer_email, FILTER_VALIDATE_EMAIL)) {
            $mail->replyTo($appointment->customer_email, $appointment->customer_name);
        }

        if (filled($appointment->customer_phone)) {
            $mail->line('**'.__('appointments.customer_phone').':** '.$appointment->customer_phone);
        }

        if ($this->previousStartAt && $this->eventType === 'rescheduled') {
            $prevFormatted = $this->previousStartAt->copy()->setTimezone($timezone)->format('M j, Y H:i')." ({$timezone})";
            $mail->line('**'.__('appointments.previous_time').':** '.$prevFormatted);
        }

        if ($this->eventType === 'cancelled' && filled($appointment->cancellation_reason)) {
            $mail->line('**'.__('appointments.cancellation_reason').':** '.$appointment->cancellation_reason);
        }

        if (filled($appointment->customer_notes)) {
            $mail->line('**'.__('appointments.customer_notes').':** '.$appointment->customer_notes);
        }

        try {
            $editUrl = AppointmentResource::getUrl('edit', ['record' => $appointment->id]);
            $mail->action(__('appointments.view_appointment'), $editUrl);
        } catch (\Throwable) {
            // Route generation may be unavailable in isolated CLI contexts
        }

        return $mail;
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(object $notifiable): array
    {
        $appointment = $this->appointment->loadMissing('appointmentType');
        $typeTitle = $appointment->appointmentType?->displayTitle() ?: __('appointments.appointment_single');

        $availability = app(AvailabilityService::class);
        $schedule = $availability->resolveSchedule($appointment->host_user_id);
        $timezone = $availability->resolveTimezone($schedule);

        $formattedStart = $appointment->start_at
            ? $appointment->start_at->copy()->setTimezone($timezone)->format('d.m.Y H:i')
            : '-';

        $title = match ($this->eventType) {
            'rescheduled' => __('appointments.notification_host_rescheduled_title', ['service' => $typeTitle]),
            'cancelled' => __('appointments.notification_host_cancelled_title', ['service' => $typeTitle]),
            default => __('appointments.notification_host_booked_title', ['service' => $typeTitle]),
        };

        $icon = match ($this->eventType) {
            'cancelled' => 'heroicon-o-x-circle',
            'rescheduled' => 'heroicon-o-arrow-path',
            default => 'heroicon-o-calendar-days',
        };

        $color = match ($this->eventType) {
            'cancelled' => 'danger',
            'rescheduled' => 'warning',
            default => $appointment->isPending() ? 'warning' : 'success',
        };

        try {
            $editUrl = AppointmentResource::getUrl('edit', ['record' => $appointment->id]);
        } catch (\Throwable) {
            $editUrl = url('/admin/appointments/'.$appointment->id.'/edit');
        }

        return FilamentNotification::make()
            ->title($title)
            ->body("{$appointment->customer_name} • {$formattedStart} ({$appointment->reference_code})")
            ->icon($icon)
            ->iconColor($color)
            ->actions([
                NotificationAction::make('view')
                    ->label(__('appointments.view_appointment'))
                    ->url($editUrl),
            ])
            ->getDatabaseMessage();
    }
}
