<?php

namespace App\Notifications;

use App\Models\Registration;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

class WaitlistPromoted extends Notification implements ShouldQueueAfterCommit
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

        return (new MailMessage)
            ->subject(__('You are in: :event', ['event' => $event->title]))
            ->greeting(__('Hi :name,', ['name' => $notifiable->name]))
            ->line(__('A slot opened up, so you have been moved off the waitlist. Your place at :event is confirmed.', ['event' => $event->title]))
            ->line(__('Your QR ticket is ready on the event page. Present it to the attendance officer at the door.'))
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

        return [
            'title' => __('You are in: :event', ['event' => $event->title]),
            'body' => __('A slot opened up, so your place is confirmed. Your QR ticket is ready.'),
            'url' => route('events.show', ['event' => $event]),
            'icon' => 'check-circle',
            'color' => 'green',
        ];
    }
}
