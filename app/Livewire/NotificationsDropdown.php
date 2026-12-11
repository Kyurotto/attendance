<?php

namespace App\Livewire;

use App\Models\User;
use Flux\Flux;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

class NotificationsDropdown extends Component
{
    public bool $showPanel = false;

    public bool $unreadOnly = false;

    public bool $showAll = false;

    #[Computed]
    public function notifications(): array
    {
        $query = $this->unreadOnly
            ? $this->user()->unreadNotifications()
            : $this->user()->notifications();

        $query->orderBy('created_at', 'desc');

        if (! $this->showAll) {
            $query->limit(15);
        }

        return $query->get()->all();
    }

    #[Computed]
    public function unreadCount(): int
    {
        return $this->user()->unreadNotifications()->count();
    }

    #[On('notify:refresh')]
    public function refreshNotifications(): void
    {
    }

    public function togglePanel(): void
    {
        $this->showPanel = ! $this->showPanel;
    }

    public function closePanel(): void
    {
        $this->showPanel = false;
    }

    public function viewAll(): void
    {
        $this->showAll = ! $this->showAll;
    }

    public function markAsRead(string $notificationId): void
    {
        $notification = $this->find($notificationId);

        if ($notification === null) {
            return;
        }

        $notification->markAsRead();
        $this->dispatch('notify:refresh');
    }

    public function markAllAsRead(): void
    {
        $this->user()->unreadNotifications()->update(['read_at' => now()]);
        $this->dispatch('notify:refresh');
        Flux::toast(variant: 'success', text: __('All notifications marked as read.'));
    }

    public function open(string $notificationId): void
    {
        $notification = $this->find($notificationId);

        if ($notification === null) {
            return;
        }

        $notification->markAsRead();

        $url = data_get($notification->data, 'url');

        if (is_string($url) && $url !== '') {
            $this->redirect($url, navigate: true);
            return;
        }

        $this->dispatch('notify:refresh');
    }

    private function find(string $notificationId): ?DatabaseNotification
    {
        return $this->user()->notifications()->whereKey($notificationId)->first();
    }

    private function user(): User
    {
        return Auth::user();
    }

    public function render()
    {
        return view('livewire.notifications-dropdown');
    }
}
