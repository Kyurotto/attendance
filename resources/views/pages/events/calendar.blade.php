<?php

use App\Models\Event;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Event calendar')] class extends Component {
    /**
     * The selected month, formatted as Y-m.
     */
    public string $month = '';

    public function mount(): void
    {
        $this->month = Carbon::now()->format('Y-m');
    }

    public function updatedMonth(): void
    {
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $this->month) !== 1) {
            $this->month = Carbon::now()->format('Y-m');
        }

        unset($this->events, $this->weeks, $this->agenda, $this->monthLabel);
    }

    public function previousMonth(): void
    {
        $this->month = $this->startOfMonth()->subMonthNoOverflow()->format('Y-m');
    }

    public function nextMonth(): void
    {
        $this->month = $this->startOfMonth()->addMonthNoOverflow()->format('Y-m');
    }

    public function currentMonth(): void
    {
        $this->month = Carbon::now()->format('Y-m');
    }

    #[Computed]
    public function monthLabel(): string
    {
        return $this->startOfMonth()->format('F Y');
    }

    /**
     * Published events that overlap the selected month, oldest first.
     *
     * @return Collection<int, Event>
     */
    #[Computed]
    public function events(): Collection
    {
        $start = $this->startOfMonth();
        $end = $start->copy()->endOfMonth();

        return Event::query()
            ->published()
            ->where('starts_at', '<=', $end)
            ->where(function ($query) use ($start) {
                $query->where('ends_at', '>=', $start)
                    ->orWhere(fn ($query) => $query->whereNull('ends_at')->where('starts_at', '>=', $start));
            })
            ->with('organizer')
            ->orderBy('starts_at')
            ->get();
    }

    /**
     * The six-week grid used by the month view, Sunday first.
     *
     * @return array<int, array<int, array{date: Carbon, inMonth: bool, isToday: bool, events: array<int, Event>}>>
     */
    #[Computed]
    public function weeks(): array
    {
        $eventsByDay = [];

        foreach ($this->events as $event) {
            $eventsByDay[$event->starts_at->format('Y-m-d')][] = $event;
        }

        $cursor = $this->startOfMonth()->startOfWeek(Carbon::SUNDAY);
        $last = $this->startOfMonth()->endOfMonth()->endOfWeek(Carbon::SATURDAY);
        $today = Carbon::now()->format('Y-m-d');
        $month = $this->month;

        $weeks = [];
        $week = [];

        while ($cursor->lessThanOrEqualTo($last)) {
            $key = $cursor->format('Y-m-d');

            $week[] = [
                'date' => $cursor->copy(),
                'inMonth' => $cursor->format('Y-m') === $month,
                'isToday' => $key === $today,
                'events' => $eventsByDay[$key] ?? [],
            ];

            if (count($week) === 7) {
                $weeks[] = $week;
                $week = [];
            }

            $cursor->addDay();
        }

        return $weeks;
    }

    /**
     * The same events grouped by day for the phone layout.
     *
     * @return array<int, array{date: Carbon, events: Collection<int, Event>}>
     */
    #[Computed]
    public function agenda(): array
    {
        $agenda = [];

        foreach ($this->events->groupBy(fn (Event $event): string => $event->starts_at->format('Y-m-d')) as $day => $events) {
            $agenda[] = [
                'date' => Carbon::parse((string) $day),
                'events' => $events,
            ];
        }

        return $agenda;
    }

    private function startOfMonth(): Carbon
    {
        return Carbon::parse($this->month.'-01')->startOfMonth();
    }
}; ?>

<div class="flex w-full flex-1 flex-col gap-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading level="1">{{ __('Event calendar') }}</flux:heading>
            <flux:subheading>{{ __('Plan ahead and add events straight to your own calendar.') }}</flux:subheading>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <flux:button icon="arrow-down-tray" :href="route('events.calendar.feed')">
                {{ __('Upcoming (.ics)') }}
            </flux:button>

            <flux:button variant="primary" icon="list-bullet" :href="route('events.browse')" wire:navigate>
                {{ __('Browse list') }}
            </flux:button>
        </div>
    </div>

    <div class="flex flex-wrap items-center justify-between gap-3">
        <flux:heading level="2" size="lg">{{ $this->monthLabel }}</flux:heading>

        <div class="flex items-center gap-1">
            <flux:button size="sm" variant="ghost" icon="chevron-left" wire:click="previousMonth" :aria-label="__('Previous month')" />

            <flux:button size="sm" variant="ghost" wire:click="currentMonth">
                {{ __('Today') }}
            </flux:button>

            <flux:button size="sm" variant="ghost" icon="chevron-right" wire:click="nextMonth" :aria-label="__('Next month')" />
        </div>
    </div>

    {{-- Month grid for tablet and desktop --}}
    <div class="hidden overflow-hidden rounded-xl border border-zinc-200 md:block dark:border-zinc-700">
        <div class="grid grid-cols-7 border-b border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900">
            @foreach ([__('Sun'), __('Mon'), __('Tue'), __('Wed'), __('Thu'), __('Fri'), __('Sat')] as $weekday)
                <div class="px-2 py-2 text-center text-xs font-medium uppercase tracking-wide text-zinc-500">
                    {{ $weekday }}
                </div>
            @endforeach
        </div>

        @foreach ($this->weeks as $week)
            <div class="grid grid-cols-7 border-b border-zinc-200 last:border-b-0 dark:border-zinc-700">
                @foreach ($week as $day)
                    <div @class([
                        'min-h-24 border-e border-zinc-200 p-1.5 last:border-e-0 dark:border-zinc-700',
                        'bg-zinc-50/60 dark:bg-zinc-900/40' => ! $day['inMonth'],
                        'bg-blue-50/60 dark:bg-blue-950/20' => $day['isToday'],
                    ])>
                        <div @class([
                            'mb-1 text-xs font-medium tabular-nums',
                            'text-blue-600 dark:text-blue-400' => $day['isToday'],
                            'text-zinc-500' => ! $day['isToday'],
                            'opacity-50' => ! $day['inMonth'],
                        ])>
                            {{ $day['date']->format('j') }}
                        </div>

                        <div class="space-y-1">
                            @foreach ($day['events'] as $event)
                                <a
                                    href="{{ route('events.show', $event) }}"
                                    wire:navigate
                                    class="block rounded-md bg-blue-600/10 px-1.5 py-1 text-xs font-medium text-blue-700 hover:bg-blue-600/20 dark:text-blue-300"
                                >
                                    <span class="tabular-nums">{{ $event->starts_at->format('g:i A') }}</span>
                                    <span class="block truncate">{{ $event->title }}</span>
                                </a>
                            @endforeach
                        </div>
                    </div>
                @endforeach
            </div>
        @endforeach
    </div>

    {{-- Agenda list for phones --}}
    <div class="space-y-5 md:hidden">
        @forelse ($this->agenda as $day)
            <div class="space-y-2">
                <flux:heading level="2" size="sm">{{ $day['date']->format('l, M j') }}</flux:heading>

                @foreach ($day['events'] as $event)
                    <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <div class="truncate font-medium">{{ $event->title }}</div>
                                <flux:text size="sm">
                                    {{ $event->starts_at->format('g:i A') }} · {{ $event->venue }}
                                </flux:text>
                            </div>

                            <flux:button
                                size="sm"
                                variant="ghost"
                                icon="calendar-days"
                                :href="route('events.calendar.event', $event)"
                                :aria-label="__('Add :event to your calendar', ['event' => $event->title])"
                            />
                        </div>
                    </div>
                @endforeach
            </div>
        @empty
            <div class="rounded-xl border border-dashed border-zinc-300 p-10 text-center dark:border-zinc-700">
                <flux:heading level="2">{{ __('Nothing scheduled') }}</flux:heading>
                <flux:text class="mt-1">{{ __('No published events fall in this month.') }}</flux:text>
            </div>
        @endforelse
    </div>
</div>
