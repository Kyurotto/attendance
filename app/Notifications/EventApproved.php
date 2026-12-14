<?php

namespace App\Notifications;

use App\Models\Event;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

class EventApproved extends Notification implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public Event $event,
    ) {
        //
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        // Database rows are written synchronously by the approval action so the
        // bell icon never waits for a queue worker; only the email is queued.
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('New event published: :title', ['title' => $this->event->title]))
            ->greeting(__('Hi :name,', ['name' => $notifiable->name]))
            ->line(__('A new event has been approved and is now open for registration.'))
            ->line($this->event->title)
            ->line(__('Starts: :date at :time', [
                'date' => $this->event->starts_at->format('M j, Y'),
                'time' => $this->event->starts_at->format('g:i A'),
            ]))
            ->line(__('Venue: :venue', ['venue' => $this->event->venue]))
            ->action(__('View event'), route('events.show', ['event' => $this->event]))
            ->salutation(__('Thanks!'));
    }

    /**
     * @return array<string, string>
     */
    public function toArray(User $notifiable): array
    {
        return [
            'title' => $this->event->title,
            'body' => __('A new event has been published and is open for registration.'),
            'url' => route('events.show', ['event' => $this->event]),
            'icon' => 'check-circle',
            'color' => 'green',
        ];
    }
}
