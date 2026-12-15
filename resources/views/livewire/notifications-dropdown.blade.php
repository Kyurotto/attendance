<div
    x-data="{ open: $wire.entangle('showPanel') }"
    @click.outside="open = false"
    @keydown.escape.window="open = false"
    wire:poll.visible.10s
    class="relative"
>
    {{-- Trigger Button --}}
    <button
        type="button"
        @click="open = ! open"
        aria-label="{{ __('Notifications') }}"
        :aria-expanded="open"
        :class="open ? 'bg-zinc-100 ring-2 ring-indigo-500/70 dark:bg-zinc-800' : ''"
        class="notification-trigger relative flex size-9 cursor-pointer items-center justify-center rounded-lg text-zinc-700 transition hover:bg-zinc-100 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 dark:text-zinc-200 dark:hover:bg-zinc-800"
    >
        <flux:icon name="bell" class="size-5 text-zinc-700 dark:text-zinc-100" />

        @if ($this->unreadCount > 0)
            <span class="absolute -top-1 -right-1 flex h-5 min-w-5 items-center justify-center rounded-full bg-red-600 px-1 text-[11px] font-bold leading-none text-white">
                {{ $this->unreadCount > 99 ? '99+' : $this->unreadCount }}
            </span>
        @endif
    </button>

    {{-- Floating Panel --}}
    <div
        x-show="open"
        x-cloak
        x-transition:enter="transition ease-out duration-150"
        x-transition:enter-start="opacity-0 scale-95 -translate-y-1"
        x-transition:enter-end="opacity-100 scale-100 translate-y-0"
        x-transition:leave="transition ease-in duration-100"
        x-transition:leave-start="opacity-100 scale-100 translate-y-0"
        x-transition:leave-end="opacity-0 scale-95 -translate-y-1"
        role="dialog"
        aria-label="{{ __('Notifications') }}"
        class="notification-panel fixed inset-x-3 top-14 z-50 overflow-hidden rounded-2xl bg-white shadow-xl ring-1 ring-zinc-200/80 sm:absolute sm:inset-x-auto sm:top-full sm:right-0 sm:mt-2 sm:w-[24rem] md:w-[26rem] dark:bg-zinc-900 dark:ring-zinc-700/80"
    >
        {{-- Panel Header --}}
        <div class="flex items-center justify-between border-b border-zinc-200 px-4 py-3 dark:border-zinc-800">
            <div class="flex items-center gap-2">
                <flux:icon name="bell" variant="solid" class="size-4 text-amber-500" />
                <span class="text-xs font-semibold tracking-wider text-zinc-700 uppercase dark:text-zinc-200">
                    {{ __('NOTIFICATIONS') }}
                </span>
            </div>

            @if ($this->unreadCount > 0)
                <span class="rounded-full bg-indigo-100 px-2.5 py-0.5 text-xs font-semibold text-indigo-700 dark:bg-indigo-950 dark:text-indigo-300">
                    {{ $this->unreadCount }} {{ __('new') }}
                </span>
            @endif
        </div>

        {{-- Scrollable Notification List --}}
        <div class="max-h-[60vh] divide-y divide-zinc-100 overflow-y-auto overscroll-contain sm:max-h-[420px] dark:divide-zinc-800">
            @forelse ($this->notifications as $notification)
                <div
                    wire:key="notification-{{ $notification->id }}"
                    class="border-l-4 px-4 py-3.5 transition-colors hover:bg-zinc-50/80 dark:hover:bg-zinc-800/50 {{ $notification->read_at === null ? 'border-l-indigo-600 dark:border-l-indigo-400' : 'border-l-transparent' }}"
                >
                    <p class="text-sm font-semibold text-zinc-900 dark:text-zinc-50">
                        {{ data_get($notification->data, 'title', __('Notification')) }}
                    </p>

                    @php($body = data_get($notification->data, 'body'))

                    @if (is_string($body) && $body !== '')
                        <p class="mt-1 text-sm leading-relaxed text-zinc-600 dark:text-zinc-400">{{ $body }}</p>
                    @endif

                    <p class="mt-1.5 text-xs text-zinc-400 dark:text-zinc-500">
                        {{ $notification->created_at?->diffForHumans() }}
                    </p>

                    {{-- Action Buttons --}}
                    <div class="mt-2.5 flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            wire:click="open('{{ $notification->id }}')"
                            class="inline-flex cursor-pointer items-center gap-1.5 rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-medium text-white transition hover:bg-indigo-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
                        >
                            <flux:icon name="arrow-right" class="size-3.5" />
                            <span>{{ __('Open') }}</span>
                        </button>

                        @if ($notification->read_at === null)
                            <button
                                type="button"
                                wire:click="markAsRead('{{ $notification->id }}')"
                                class="inline-flex cursor-pointer items-center gap-1.5 rounded-lg border border-zinc-200 bg-white px-3 py-1.5 text-xs font-medium text-zinc-700 transition hover:bg-zinc-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-200 dark:hover:bg-zinc-700"
                            >
                                <flux:icon name="check" class="size-3.5" />
                                <span>{{ __('Mark read') }}</span>
                            </button>
                        @endif
                    </div>
                </div>
            @empty
                <div class="px-4 py-8 text-center">
                    <p class="text-sm font-semibold text-zinc-900 dark:text-zinc-50">
                        {{ __('No notifications yet') }}
                    </p>
                    <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                        {{ __('Register for an event and updates will show up here.') }}
                    </p>
                </div>
            @endforelse
        </div>

        {{-- Panel Footer --}}
        <div class="flex items-center justify-between border-t border-zinc-200 bg-zinc-50/70 px-4 py-2.5 dark:border-zinc-800 dark:bg-zinc-900">
            <button
                type="button"
                wire:click="viewAll"
                class="cursor-pointer text-sm font-medium text-indigo-600 transition hover:text-indigo-700 focus-visible:outline-none focus-visible:underline dark:text-indigo-400 dark:hover:text-indigo-300"
            >
                {{ $showAll ? __('Show recent') : __('View all') }}
            </button>

            <button
                type="button"
                wire:click="markAllAsRead"
                @disabled($this->unreadCount === 0)
                class="cursor-pointer text-sm font-medium text-zinc-600 transition hover:text-zinc-900 disabled:cursor-not-allowed disabled:opacity-40 focus-visible:outline-none focus-visible:underline dark:text-zinc-400 dark:hover:text-zinc-100"
            >
                {{ __('Mark all as read') }}
            </button>
        </div>
    </div>
</div>
