<?php

use App\Models\Event;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Browse events')] class extends Component {
    public string $search = '';

    /**
     * Published events that have not ended yet.
     *
     * @return Collection<int, Event>
     */
    #[Computed]
    public function events(): Collection
    {
        return Event::query()
            ->published()
            ->notEnded()
            ->when($this->search !== '', function ($query) {
                $term = '%'.$this->search.'%';

                $query->where(function ($query) use ($term) {
                    $query->where('title', 'like', $term)
                        ->orWhere('venue', 'like', $term)
                        ->orWhere('description', 'like', $term);
                });
            })
            ->with([
                'organizer',
                'registrations' => fn ($query) => $query->where('user_id', Auth::id()),
            ])
            ->withCount(['registrations as registered_count' => fn ($query) => $query->active()])
            ->orderBy('starts_at')
            ->get();
    }
}; ?>

<div class="flex w-full flex-1 flex-col gap-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading level="1">{{ __('Browse events') }}</flux:heading>
            <flux:subheading>{{ __('Register for upcoming events and keep your check-in QR handy.') }}</flux:subheading>
        </div>

        <flux:input
            wire:model.live.debounce.400ms="search"
            icon="magnifying-glass"
            :placeholder="__('Search events or venues')"
            class="w-full sm:w-72"
        />
    </div>

    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
        @forelse ($this->events as $event)
            @php($registration = $event->registrations->first())

            <div class="flex flex-col justify-between gap-4 rounded-xl border border-zinc-200 p-5 dark:border-zinc-700">
                <div class="space-y-3">
                    <div class="flex items-start justify-between gap-3">
                        <div>
                            <flux:heading level="2" size="lg">{{ $event->title }}</flux:heading>
                            <flux:text size="sm">{{ $event->organizer->name }}</flux:text>
                        </div>

                        @if ($registration)
                            <flux:badge :color="$registration->status->color()" size="sm">
                                {{ $registration->status->label() }}
                            </flux:badge>
                        @elseif ($event->max_participants !== null && $event->registered_count >= $event->max_participants)
                            <flux:badge color="amber" size="sm">{{ __('Full') }}</flux:badge>
                        @endif
                    </div>

                    <div class="space-y-1">
                        <flux:text size="sm" class="flex items-center gap-2">
                            <flux:icon.calendar-days variant="micro" class="text-zinc-400" />
                            {{ $event->starts_at->format('D, M j, Y') }} at {{ $event->starts_at->format('g:i A') }}
                        </flux:text>

                        <flux:text size="sm" class="flex items-center gap-2">
                            <flux:icon.map-pin variant="micro" class="text-zinc-400" />
                            {{ $event->venue }}
                        </flux:text>
                    </div>

                    @if ($event->description)
                        <flux:text size="sm">{{ Str::limit($event->description, 140) }}</flux:text>
                    @endif
                </div>

                <div class="flex items-center justify-between gap-3">
                    <flux:text size="sm">
                        @if ($event->max_participants !== null)
                            {{ __(':registered / :max registered', ['registered' => $event->registered_count, 'max' => $event->max_participants]) }}
                        @else
                            {{ __(':registered registered', ['registered' => $event->registered_count]) }}
                        @endif
                    </flux:text>

                    <flux:button size="sm" variant="primary" :href="route('events.show', $event)" wire:navigate>
                        {{ __('View event') }}
                    </flux:button>
                </div>
            </div>
        @empty
            <div class="col-span-full rounded-xl border border-dashed border-zinc-300 p-10 text-center dark:border-zinc-700">
                <flux:heading level="2">{{ __('No upcoming events') }}</flux:heading>
                <flux:text class="mt-1">
                    {{ $this->search !== '' ? __('No events match your search.') : __('Check back later for newly published events.') }}
                </flux:text>
            </div>
        @endforelse
    </div>
</div>
