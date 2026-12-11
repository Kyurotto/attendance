<?php

namespace App\Notifications;

use App\Models\Registration;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

/**
 * Tells an attendee that their public signup was not approved.
 */
class RegistrationRejected extends Notification implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public Registration $registration,
        public string $reason,
    ) {
        //
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $this->registration->loadMissing('event');

        $event = $this->registration->event;

        return (new MailMessage)
            ->subject(__('Registration not approved: :event', ['event' => $event->title]))
            ->greeting(__('Hi :name,', ['name' => $notifiable->name]))
            ->line(__('Your signup for :event was not approved.', ['event' => $event->title]))
            ->line(__('Reason: :reason', ['reason' => $this->reason]))
            ->line(__('Contact the organizer if you believe this was a mistake.'))
            ->action(__('Browse other events'), route('events.browse'))
            ->salutation(__('EventSync'));
    }

    /**
     * @return array<string, string>
     */
    public function toArray(User $notifiable): array
    {
        $this->registration->loadMissing('event');

        $event = $this->registration->event;

        return [
            'title' => __('Registration not approved: :event', ['event' => $event->title]),
            'body' => $this->reason,
            'url' => route('events.browse'),
            'icon' => 'x-circle',
            'color' => 'red',
        ];
    }
}
