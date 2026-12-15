<?php

use App\Models\Event;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Scan to check in')] class extends Component {
    #[Locked]
    public Event $event;

    public function mount(Event $event): void
    {
        $user = Auth::user();

        abort_unless($event->isVisibleTo($user), 404);

        $this->event = $event;
    }
}; ?>

<div class="flex w-full flex-1 flex-col gap-6">
    <div>
        <flux:button size="sm" variant="ghost" icon="arrow-left" :href="route('events.browse')" wire:navigate>
            {{ __('All events') }}
        </flux:button>
    </div>

    <div class="mx-auto w-full max-w-xl space-y-6 rounded-xl border border-zinc-200 p-6 dark:border-zinc-700">
        <div>
            <flux:heading level="1">{{ __('Scan to check in') }}</flux:heading>
            <flux:subheading>{{ $event->title }}</flux:subheading>
        </div>

        <div class="rounded-lg bg-zinc-50 p-4 dark:bg-zinc-900">
            <flux:heading size="sm">{{ Auth::user()->name }}</flux:heading>

            <flux:text size="sm" class="mt-1">
                @if (Auth::user()->student)
                    {{ __('Student no. :number', ['number' => Auth::user()->student->student_no]) }}
                    @if (Auth::user()->student->department)
                        · {{ Auth::user()->student->department->code }}
                    @endif
                @else
                    {{ Auth::user()->email }}
                @endif
            </flux:text>
        </div>

        <flux:text size="sm" class="text-center text-zinc-500">
            {{ __('Point your camera at the QR code displayed at the venue.') }}
        </flux:text>

        <div x-data="ticketScanner()" class="space-y-2">
            {{-- Live scanner: works over HTTPS (the tunnel) and on localhost. --}}
            <div x-show="cameraAvailable" class="space-y-2">
                <div class="relative overflow-hidden rounded-lg" x-bind:class="starting && 'min-h-48'">
                    <div id="ticket-qr-reader" wire:ignore class="[&_video]:w-full"></div>

                    <div
                        x-cloak
                        x-show="starting"
                        class="absolute inset-0 z-10 flex items-center justify-center gap-2 bg-zinc-50/95 text-sm text-zinc-600 dark:bg-zinc-900/95 dark:text-zinc-300"
                    >
                        <flux:icon.loading variant="mini" />
                        <span>{{ __('Starting camera...') }}</span>
                    </div>
                </div>

                <flux:button variant="primary" class="w-full" icon="camera" type="button" x-on:click="running ? stop() : start()" x-bind:disabled="starting">
                    <span x-show="! running">{{ __('Scan QR code') }}</span>
                    <span x-cloak x-show="running">{{ __('Stop scanning') }}</span>
                </flux:button>
            </div>

            {{-- Plain http:// blocks the camera, so photograph the code instead. --}}
            <div x-show="! cameraAvailable" class="space-y-2">
                <input
                    type="file"
                    accept="image/*"
                    capture="environment"
                    class="hidden"
                    x-ref="photo"
                    x-on:change="handlePhoto"
                />

                <flux:button variant="primary" class="w-full" icon="camera" type="button" x-on:click="$refs.photo.click()" x-bind:disabled="busy">
                    <span x-show="! busy">{{ __('Scan QR code') }}</span>
                    <span x-cloak x-show="busy">{{ __('Reading photo...') }}</span>
                </flux:button>
            </div>

            <flux:text x-cloak x-show="error" x-text="error" class="text-red-600 dark:text-red-400"></flux:text>
        </div>

        <div class="space-y-1 rounded-lg bg-zinc-50 p-3 dark:bg-zinc-900">
            <flux:text size="sm" class="font-medium">{{ __('Attendance windows') }}</flux:text>

            @foreach ($event->attendanceWindows() as $window)
                <flux:text size="sm" wire:key="scan-window-{{ $window['period'] }}-{{ $window['type'] }}">
                    {{ $window['label'] }}: {{ $window['opens']->format('g:i A') }} – {{ $window['closes']->format('g:i A') }}
                </flux:text>
            @endforeach

            <flux:text size="sm">
                {{ __('Scan the event QR to time in. A time in after its window is recorded as late. Time out needs its own window.') }}
            </flux:text>
        </div>

        <div class="flex flex-wrap gap-2">
            <flux:button variant="ghost" :href="route('registrations.index')" wire:navigate>
                {{ __('My registrations') }}
            </flux:button>

            <flux:button variant="ghost" :href="route('dashboard')" wire:navigate>
                {{ __('Dashboard') }}
            </flux:button>
        </div>
    </div>
</div>