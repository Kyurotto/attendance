<?php

use App\Models\Registration;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('My registrations')] class extends Component {
    use WithPagination;

    /**
     * The registrations belonging to the current user, newest first.
     */
    #[Computed]
    public function registrations(): LengthAwarePaginator
    {
        return Registration::query()
            ->where('user_id', Auth::id())
            ->with(['event.organizer', 'feedback'])
            ->whereHas('event')
            ->orderByDesc('registered_at')
            ->paginate(10);
    }
}; ?>

<div class="flex w-full flex-1 flex-col gap-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading level="1">{{ __('My registrations') }}</flux:heading>
            <flux:subheading>{{ __('Your QR tickets for every event you signed up for.') }}</flux:subheading>
        </div>

        <div class="flex flex-wrap gap-2">
            <flux:button icon="arrow-down-tray" :href="route('registrations.calendar')">
                {{ __('Download calendar') }}
            </flux:button>

            <flux:button variant="primary" icon="calendar-days" :href="route('events.browse')" wire:navigate>
                {{ __('Browse events') }}
            </flux:button>
        </div>
    </div>

    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
        @forelse ($this->registrations as $registration)
            <div class="flex flex-col gap-4 rounded-xl border border-zinc-200 p-5 dark:border-zinc-700">
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <flux:heading level="2" size="sm">{{ $registration->event->title }}</flux:heading>
                        <flux:text size="sm">{{ $registration->event->starts_at->format('D, M j, Y g:i A') }}</flux:text>
                        <flux:text size="sm">{{ $registration->event->venue }}</flux:text>
                    </div>

                    <flux:badge :color="$registration->status->color()" size="sm">
                        {{ $registration->status->label() }}
                    </flux:badge>
                </div>

                @if ($registration->status === \App\Enums\RegistrationStatus::Registered)
                    <div class="rounded-lg bg-white p-3 ring-1 ring-zinc-200">
                        <div class="mx-auto w-full max-w-[140px]">
                            {!! \App\Support\QrCode::svg($registration->qrUrl(), 140, 1) !!}
                        </div>
                    </div>
                @elseif ($registration->isCheckedIn())
                    <flux:callout variant="success" icon="check-circle">
                        <flux:callout.text>
                            {{ __('Checked in at :time.', ['time' => $registration->checked_in_at?->format('M j, g:i A')]) }}
                        </flux:callout.text>
                    </flux:callout>

                    @if ($registration->event->hasEnded())
                        <flux:button variant="primary" icon="arrow-down-tray" class="w-full" :href="route('certificates.download', $registration)">
                            {{ __('Download certificate') }}
                        </flux:button>

                        <div class="border-t border-zinc-200 pt-4 dark:border-zinc-700">
                            <livewire:feedback-form :registration="$registration" :key="'feedback-'.$registration->id" />
                        </div>
                    @endif
                @elseif ($registration->isWaitlisted())
                    <flux:callout variant="warning" icon="clock">
                        <flux:callout.text>
                            {{ __('You are on the waitlist. If a slot opens up, you will be promoted automatically and notified by email.') }}
                        </flux:callout.text>
                    </flux:callout>
                @else
                    <flux:text size="sm">{{ __('This registration was cancelled.') }}</flux:text>
                @endif

                <div class="mt-auto flex flex-wrap items-center justify-between gap-2">
                    <flux:button size="sm" variant="ghost" :href="route('events.show', $registration->event)" wire:navigate>
                        {{ __('Open event') }}
                    </flux:button>

                    <flux:button
                        size="sm"
                        variant="ghost"
                        icon="calendar-days"
                        :href="route('events.calendar.event', $registration->event)"
                    >
                        {{ __('Add to calendar') }}
                    </flux:button>
                </div>
            </div>
        @empty
            <div class="col-span-full rounded-xl border border-dashed border-zinc-300 p-10 text-center dark:border-zinc-700">
                <flux:heading level="2">{{ __('No registrations yet') }}</flux:heading>
                <flux:text class="mt-1">{{ __('Events you register for will appear here with their QR ticket.') }}</flux:text>

                <flux:button class="mt-4" variant="primary" :href="route('events.browse')" wire:navigate>
                    {{ __('Browse events') }}
                </flux:button>
            </div>
        @endforelse
    </div>

    @if ($this->registrations->lastPage() > 1)
        <nav aria-label="Pagination Navigation" class="flex flex-wrap items-center justify-center gap-1.5 print:hidden sm:justify-between">
            <p class="order-3 w-full text-center text-base text-zinc-500 sm:order-none sm:w-auto sm:text-start dark:text-zinc-400">
                {{ __('Showing :from–:to of :total', ['from' => $this->registrations->firstItem(), 'to' => $this->registrations->lastItem(), 'total' => $this->registrations->total()]) }}
            </p>

            <div class="flex flex-wrap items-center justify-center gap-1.5">
                <button type="button" aria-label="{{ __('Previous page') }}" class="inline-flex min-h-12 items-center gap-2 rounded-lg px-4 text-base font-medium text-zinc-700 transition hover:bg-zinc-100 disabled:pointer-events-none disabled:opacity-40 dark:text-zinc-300 dark:hover:bg-zinc-800" wire:click="previousPage" @disabled($this->registrations->onFirstPage())>
                    <svg class="size-5 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m14.25 6-6 6 6 6" /></svg>
                    <span class="hidden sm:inline">{{ __('Previous') }}</span>
                </button>

                @foreach (range(1, $this->registrations->lastPage()) as $page)
                    <button type="button" aria-label="{{ __('Go to page :page', ['page' => $page]) }}" class="inline-flex min-h-12 min-w-12 items-center justify-center rounded-lg px-3 text-base font-medium transition {{ $page === $this->registrations->currentPage() ? 'bg-zinc-900 text-white dark:bg-zinc-100 dark:text-zinc-900' : 'text-zinc-700 hover:bg-zinc-100 dark:text-zinc-300 dark:hover:bg-zinc-800' }}" wire:click="gotoPage({{ $page }})" @if ($page === $this->registrations->currentPage()) aria-current="page" @endif>{{ $page }}</button>
                @endforeach

                <button type="button" aria-label="{{ __('Next page') }}" class="inline-flex min-h-12 items-center gap-2 rounded-lg px-4 text-base font-medium text-zinc-700 transition hover:bg-zinc-100 disabled:pointer-events-none disabled:opacity-40 dark:text-zinc-300 dark:hover:bg-zinc-800" wire:click="nextPage" @disabled($this->registrations->hasMorePages() === false)>
                    <span class="hidden sm:inline">{{ __('Next') }}</span>
                    <svg class="size-5 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m9.75 6 6 6-6 6" /></svg>
                </button>
            </div>
        </nav>
    @endif
</div>
