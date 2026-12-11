<?php

namespace App\Notifications;

use App\Models\Registration;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

class RegistrationConfirmed extends Notification implements ShouldQueue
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
        $this->registration->loadMissing('event');

        $event = $this->registration->event;

        $message = (new MailMessage)
            ->subject($this->registration->isWaitlisted()
                ? __('Waitlisted: :event', ['event' => $event->title])
                : __('You are registered: :event', ['event' => $event->title]))
            ->greeting(__('Hi :name,', ['name' => $notifiable->name]));

        if ($this->registration->isWaitlisted()) {
            $message
                ->line(__('The event is full, so you are on the waitlist for :event.', ['event' => $event->title]))
                ->line(__('You will be moved into a slot if someone withdraws. Watch the event page for updates.'));
        } else {
            $message
                ->line(__('Your slot for :event is confirmed.', ['event' => $event->title]))
                ->line(__('Your QR ticket is ready on the event page. Present it to the attendance officer at the door.'))
                ->line(__('QR scanning opens one hour before the event starts.'));
        }

        return $message
            ->line(__('When: :date', ['date' => $event->starts_at->format('l, F j, Y g:i A')]))
            ->line(__('Where: :venue', ['venue' => $event->venue]))
            ->action(__('View your ticket'), route('events.show', ['event' => $event]))
            ->salutation(__('See you there!'));
    }

    /**
     * @return array<string, string>
     */
    public function toArray(User $notifiable): array
    {
        $this->registration->loadMissing('event');

        $event = $this->registration->event;
        $waitlisted = $this->registration->isWaitlisted();

        return [
            'title' => $waitlisted
                ? __('Waitlisted: :event', ['event' => $event->title])
                : __('You are registered: :event', ['event' => $event->title]),
            'body' => $waitlisted
                ? __('The event is full, so you are on the waitlist. We will tell you if a slot opens up.')
                : __('Your slot is confirmed. Present your QR ticket at the door.'),
            'url' => route('events.show', ['event' => $event]),
            'icon' => $waitlisted ? 'clock' : 'ticket',
            'color' => $waitlisted ? 'amber' : 'blue',
        ];
    }
}
