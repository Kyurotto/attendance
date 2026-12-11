<?php

use App\Models\User;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Notifications')] class extends Component {
    use WithPagination;

    /**
     * The active list: every notification or only unread ones.
     */
    #[Url]
    public string $filter = 'all';

    /**
     * The current user's notifications, newest first.
     */
    #[Computed]
    public function notifications(): LengthAwarePaginator
    {
        return $this->user()->notifications()
            ->when($this->filter === 'unread', fn ($query) => $query->whereNull('read_at'))
            ->paginate(20);
    }

    #[Computed]
    public function unreadCount(): int
    {
        return $this->user()->unreadNotifications()->count();
    }

    public function updatedFilter(): void
    {
        $this->resetPage();
    }

    public function markAsRead(string $notificationId): void
    {
        $notification = $this->find($notificationId);

        if ($notification === null) {
            return;
        }

        $notification->markAsRead();

        $this->refresh();
    }

    public function markAllAsRead(): void
    {
        $this->user()->unreadNotifications()->update(['read_at' => now()]);

        $this->refresh();

        Flux::toast(variant: 'success', text: __('All notifications marked as read.'));
    }

    /**
     * Mark a notification as read and follow its link.
     */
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

        $this->refresh();
    }

    public function delete(string $notificationId): void
    {
        $this->user()->notifications()->whereKey($notificationId)->delete();

        $this->refresh();
    }

    /**
     * Find one of the current user's notifications.
     */
    private function find(string $notificationId): ?DatabaseNotification
    {
        return $this->user()->notifications()->whereKey($notificationId)->first();
    }

    private function refresh(): void
    {
        unset($this->notifications, $this->unreadCount);
    }

    private function user(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }
}; ?>

<div class="flex w-full flex-1 flex-col gap-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading level="1">{{ __('Notifications') }}</flux:heading>
            <flux:subheading>{{ __('Updates about your registrations, waitlists and events you attend.') }}</flux:subheading>
        </div>

        <flux:button
            variant="primary"
            icon="check"
            wire:click="markAllAsRead"
            :disabled="$this->unreadCount === 0"
        >
            {{ __('Mark all as read') }}
        </flux:button>
    </div>

    <div class="flex flex-wrap items-center gap-2">
        <flux:button
            size="sm"
            :variant="$filter === 'all' ? 'primary' : 'ghost'"
            wire:click="$set('filter', 'all')"
        >
            {{ __('All') }}
        </flux:button>

        <flux:button
            size="sm"
            :variant="$filter === 'unread' ? 'primary' : 'ghost'"
            wire:click="$set('filter', 'unread')"
        >
            {{ __('Unread') }}

            @if ($this->unreadCount > 0)
                <flux:badge size="sm" color="blue">{{ $this->unreadCount }}</flux:badge>
            @endif
        </flux:button>
    </div>

    <div class="space-y-3">
        @forelse ($this->notifications as $notification)
            <div
                wire:key="notification-{{ $notification->id }}"
                @class([
                    'flex flex-col gap-3 rounded-xl border p-4 sm:flex-row sm:items-start',
                    'border-blue-200 bg-blue-50/50 dark:border-blue-900/60 dark:bg-blue-950/20' => $notification->read_at === null,
                    'border-zinc-200 dark:border-zinc-700' => $notification->read_at !== null,
                ])
            >
                <div class="flex size-9 shrink-0 items-center justify-center rounded-full bg-white text-zinc-600 shadow-xs dark:bg-zinc-800 dark:text-zinc-300">
                    <flux:icon :name="data_get($notification->data, 'icon', 'bell')" variant="outline" class="size-5" />
                </div>

                <div class="min-w-0 flex-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="font-medium">{{ data_get($notification->data, 'title', __('Notification')) }}</span>

                        @if ($notification->read_at === null)
                            <flux:badge size="sm" :color="data_get($notification->data, 'color', 'blue')">
                                {{ __('New') }}
                            </flux:badge>
                        @endif
                    </div>

                    @php($body = data_get($notification->data, 'body'))

                    @if (is_string($body) && $body !== '')
                        <flux:text size="sm" class="mt-1 whitespace-pre-line">{{ $body }}</flux:text>
                    @endif

                    <flux:text size="sm" class="mt-1 text-zinc-500">
                        {{ $notification->created_at?->diffForHumans() }}
                    </flux:text>
                </div>

                <div class="flex shrink-0 flex-wrap items-center gap-1">
                    <flux:button
                        size="sm"
                        variant="ghost"
                        icon="arrow-top-right-on-square"
                        wire:click="open('{{ $notification->id }}')"
                    >
                        {{ __('Open') }}
                    </flux:button>

                    @if ($notification->read_at === null)
                        <flux:button
                            size="sm"
                            variant="ghost"
                            icon="check"
                            wire:click="markAsRead('{{ $notification->id }}')"
                            :aria-label="__('Mark as read')"
                            :tooltip="__('Mark as read')"
                        />
                    @endif

                    <flux:button
                        size="sm"
                        variant="ghost"
                        icon="trash"
                        wire:click="delete('{{ $notification->id }}')"
                        wire:confirm="{{ __('Delete this notification?') }}"
                        :aria-label="__('Delete')"
                        :tooltip="__('Delete')"
                    />
                </div>
            </div>
        @empty
            <div class="rounded-xl border border-dashed border-zinc-300 p-10 text-center dark:border-zinc-700">
                <flux:heading level="2">
                    {{ $filter === 'unread' ? __('You are all caught up') : __('No notifications yet') }}
                </flux:heading>

                <flux:text class="mt-1">
                    {{ $filter === 'unread'
                        ? __('Every notification has been read.')
                        : __('Register for an event and updates will show up here.') }}
                </flux:text>
            </div>
        @endforelse
    </div>

    {{ $this->notifications->links() }}
</div>
