<?php

namespace App\Notifications;

use App\Models\Registration;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

class EventReminder extends Notification implements ShouldQueue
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
            ->subject(__('Reminder: :event starts soon', ['event' => $event->title]))
            ->greeting(__('Hi :name,', ['name' => $notifiable->name]))
            ->line(__(':event is starting soon.', ['event' => $event->title]))
            ->line(__('When: :date', ['date' => $event->starts_at->format('l, F j, Y g:i A')]))
            ->line(__('Where: :venue', ['venue' => $event->venue]))
            ->line(__('Open the event page to pull up your QR ticket before you arrive.'))
            ->action(__('Open my ticket'), route('events.show', ['event' => $event]))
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
            'title' => __('Reminder: :event starts soon', ['event' => $event->title]),
            'body' => __(':date at :venue. Open the event to pull up your QR ticket.', [
                'date' => $event->starts_at->format('l, F j, g:i A'),
                'venue' => $event->venue,
            ]),
            'url' => route('events.show', ['event' => $event]),
            'icon' => 'clock',
            'color' => 'amber',
        ];
    }
}
