<?php

namespace App\Notifications;

use App\Models\Event;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

class EventAnnouncementPosted extends Notification implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public Event $event,
        public string $title,
        public string $body,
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
            ->subject(__('Announcement: :title', ['title' => $this->title]))
            ->greeting(__('Hi :name,', ['name' => $notifiable->name]))
            ->line(__('There is a new announcement for :event.', ['event' => $this->event->title]))
            ->line($this->title)
            ->line($this->body)
            ->action(__('Open the event'), route('events.show', ['event' => $this->event]))
            ->salutation(__('Thanks!'));
    }

    /**
     * @return array<string, string>
     */
    public function toArray(User $notifiable): array
    {
        return [
            'title' => $this->title,
            'body' => $this->body,
            'url' => route('events.show', ['event' => $this->event]),
            'icon' => 'megaphone',
            'color' => 'purple',
        ];
    }
}
