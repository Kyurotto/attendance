<?php

namespace App\Notifications;

use App\Models\Event;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

class EventUpdated extends Notification implements ShouldQueue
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
        return ['database', 'mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('Event updated: :title', ['title' => $this->event->title]))
            ->greeting(__('Hi :name,', ['name' => $notifiable->name]))
            ->line(__('An event you can attend has been updated.'))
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
            'body' => __('An event has been updated.'),
            'url' => route('events.show', ['event' => $this->event]),
            'icon' => 'arrow-path',
            'color' => 'blue',
        ];
    }
}
