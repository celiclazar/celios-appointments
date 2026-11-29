<?php

namespace Modules\Appointments\Notifications;

use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Appointments\Drivers\IcsDriver;
use Modules\Appointments\Models\Appointment;
use Modules\Appointments\Services\AvailabilityService;

class CustomerAppointmentNotification extends Notification implements ShouldQueue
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
        return ['mail'];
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
            'confirmed' => __('appointments.email_customer_confirmed_subject', ['service' => $typeTitle, 'ref' => $appointment->reference_code]),
            'rescheduled' => __('appointments.email_customer_rescheduled_subject', ['service' => $typeTitle, 'ref' => $appointment->reference_code]),
            'cancelled' => __('appointments.email_customer_cancelled_subject', ['service' => $typeTitle, 'ref' => $appointment->reference_code]),
            default => $appointment->isPending()
                ? __('appointments.email_customer_pending_subject', ['service' => $typeTitle, 'ref' => $appointment->reference_code])
                : __('appointments.email_customer_booked_subject', ['service' => $typeTitle, 'ref' => $appointment->reference_code]),
        };

        $intro = match ($this->eventType) {
            'confirmed' => __('appointments.email_customer_confirmed_intro', ['service' => $typeTitle]),
            'rescheduled' => __('appointments.email_customer_rescheduled_intro', ['service' => $typeTitle]),
            'cancelled' => __('appointments.email_customer_cancelled_intro', ['service' => $typeTitle]),
            default => $appointment->isPending()
                ? __('appointments.email_customer_pending_intro', ['service' => $typeTitle])
                : __('appointments.email_customer_booked_intro', ['service' => $typeTitle]),
        };

        $mail = (new MailMessage)
            ->subject($subject)
            ->greeting(__('appointments.email_greeting', ['name' => $appointment->customer_name]))
            ->line($intro)
            ->line('**'.__('appointments.ref').':** '.$appointment->reference_code)
            ->line('**'.__('appointments.scheduled_time').':** '.$formattedStart);

        if ($this->previousStartAt && $this->eventType === 'rescheduled') {
            $prevFormatted = $this->previousStartAt->copy()->setTimezone($timezone)->format('M j, Y H:i')." ({$timezone})";
            $mail->line('**'.__('appointments.previous_time').':** '.$prevFormatted);
        }

        if ($appointment->hostUser) {
            $mail->line('**'.__('appointments.host_staff').':** '.$appointment->hostUser->name);

            if (filled($appointment->hostUser->email) && filter_var($appointment->hostUser->email, FILTER_VALIDATE_EMAIL)) {
                $mail->replyTo($appointment->hostUser->email, $appointment->hostUser->name);
            }
        }

        if ($this->eventType === 'cancelled' && filled($appointment->cancellation_reason)) {
            $mail->line('**'.__('appointments.cancellation_reason').':** '.$appointment->cancellation_reason);
        }

        if (
            $this->eventType !== 'cancelled'
            && filled($appointment->meeting_url)
            && preg_match('#^https?://#i', (string) $appointment->meeting_url) === 1
        ) {
            $mail->action(__('appointments.join_meeting'), (string) $appointment->meeting_url);
        } elseif ($this->eventType !== 'cancelled' && filled($appointment->appointmentType?->location_details)) {
            $mail->line('**'.__('appointments.location').':** '.$appointment->appointmentType->location_details);
        }

        if ($appointment->start_at && $appointment->end_at) {
            try {
                $icsContent = app(IcsDriver::class)->generateForAppointment($appointment);
                $safeCode = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $appointment->reference_code) ?: 'invite';
                $mail->attachData($icsContent, "appointment-{$safeCode}.ics", [
                    'mime' => 'text/calendar; charset=utf-8',
                ]);
            } catch (\Throwable) {
                // Never block email delivery if ICS attachment generation fails
            }
        }

        return $mail;
    }
}
