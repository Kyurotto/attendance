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
 * Tells an organizer that a public signup is waiting for approval.
 */
class RegistrationPending extends Notification implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public Registration $registration)
    {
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
        $this->registration->loadMissing(['event', 'user']);

        $event = $this->registration->event;

        return (new MailMessage)
            ->subject(__('Approval needed: :event', ['event' => $event->title]))
            ->greeting(__('Hi :name,', ['name' => $notifiable->name]))
            ->line(__(':attendee signed up for :event through the public link.', [
                'attendee' => $this->registration->user->name,
                'event' => $event->title,
            ]))
            ->line(__('Approve or reject the signup from the attendee list.'))
            ->action(__('Review signups'), route('events.attendees', ['event' => $event]))
            ->salutation(__('EventSync'));
    }

    /**
     * @return array<string, string>
     */
    public function toArray(User $notifiable): array
    {
        $this->registration->loadMissing(['event', 'user']);

        $event = $this->registration->event;

        return [
            'title' => __('Approval needed: :event', ['event' => $event->title]),
            'body' => __(':attendee signed up and is waiting for approval.', [
                'attendee' => $this->registration->user->name,
            ]),
            'url' => route('events.attendees', ['event' => $event]),
            'icon' => 'user-group',
            'color' => 'amber',
        ];
    }
}
