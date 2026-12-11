<?php

use App\Models\AuditLog;
use App\Models\Event;
use App\Models\EventSession;
use Flux\Flux;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Event sessions')] class extends Component {
    #[Locked]
    public Event $event;

    public ?int $editingId = null;

    public string $title = '';

    public string $venue = '';

    public string $startsAt = '';

    public string $endsAt = '';

    public bool $isRequired = true;

    public int $sortOrder = 0;

    public function mount(Event $event): void
    {
        abort_unless($event->isVisibleTo(Auth::user()), 404);
        abort_unless($event->isManagedBy(Auth::user()), 403);

        $this->event = $event;
        $this->resetForm();
    }

    /**
     * The sessions of the event with their attendance totals.
     *
     * @return Collection<int, EventSession>
     */
    #[Computed]
    public function sessions(): Collection
    {
        return $this->event->sessions()->withCount('attendance')->get();
    }

    #[Computed]
    public function attendeeCount(): int
    {
        return $this->event->registrations()->active()->count();
    }

    public function startCreate(): void
    {
        $this->resetForm();
    }

    public function edit(int $sessionId): void
    {
        abort_unless($this->event->isManagedBy(Auth::user()), 403);

        $session = $this->event->sessions()->findOrFail($sessionId);

        $this->editingId = $session->id;
        $this->title = $session->title;
        $this->venue = (string) $session->venue;
        $this->startsAt = $session->starts_at->format('Y-m-d\TH:i');
        $this->endsAt = $session->ends_at?->format('Y-m-d\TH:i') ?? '';
        $this->isRequired = $session->is_required;
        $this->sortOrder = $session->sort_order;
    }

    public function save(): void
    {
        abort_unless($this->event->isManagedBy(Auth::user()), 403);

        $validated = $this->validate([
            'title' => ['required', 'string', 'max:120'],
            'venue' => ['nullable', 'string', 'max:255'],
            'startsAt' => ['required', 'date'],
            'endsAt' => ['nullable', 'date', 'after_or_equal:startsAt'],
            'isRequired' => ['boolean'],
            'sortOrder' => ['required', 'integer', 'min:0', 'max:999'],
        ]);

        $attributes = [
            'title' => $validated['title'],
            'venue' => trim((string) ($validated['venue'] ?? '')) !== '' ? $validated['venue'] : null,
            'starts_at' => Carbon::parse($validated['startsAt']),
            'ends_at' => filled($validated['endsAt'] ?? null) ? Carbon::parse($validated['endsAt']) : null,
            'is_required' => $validated['isRequired'],
            'sort_order' => $validated['sortOrder'],
        ];

        $session = $this->editingId !== null
            ? $this->event->sessions()->findOrFail($this->editingId)
            : new EventSession(['event_id' => $this->event->id]);

        $session->fill($attributes);
        $session->event_id = $this->event->id;
        $session->save();

        AuditLog::record(
            'event.session.saved',
            sprintf('%s saved the session "%s" for %s.', Auth::user()->name, $session->title, $this->event->title),
            $session,
            ['required' => $session->is_required],
        );

        $this->resetForm();
        unset($this->sessions);

        Flux::toast(variant: 'success', text: __('Session saved.'));
    }

    public function delete(int $sessionId): void
    {
        abort_unless($this->event->isManagedBy(Auth::user()), 403);

        $session = $this->event->sessions()->findOrFail($sessionId);

        $session->delete();

        AuditLog::record(
            'event.session.deleted',
            sprintf('%s deleted the session "%s" from %s.', Auth::user()->name, $session->title, $this->event->title),
            $this->event,
        );

        if ($this->editingId === $sessionId) {
            $this->resetForm();
        }

        unset($this->sessions);

        Flux::toast(variant: 'success', text: __('Session deleted.'));
    }

    private function resetForm(): void
    {
        $this->resetValidation();
        $this->editingId = null;
        $this->title = '';
        $this->venue = '';
        $this->startsAt = $this->event->starts_at->format('Y-m-d\TH:i');
        $this->endsAt = $this->event->ends_at?->format('Y-m-d\TH:i') ?? '';
        $this->isRequired = true;
        $this->sortOrder = (int) ($this->event->sessions()->max('sort_order') ?? 0) + 1;
    }
}; ?>

<div class="flex w-full flex-1 flex-col gap-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div class="space-y-1">
            <flux:button size="sm" variant="ghost" icon="arrow-left" :href="route('events.show', $event)" wire:navigate>
                {{ __('Event details') }}
            </flux:button>

            <flux:heading level="1">{{ __('Sessions') }}</flux:heading>
            <flux:subheading>
                {{ __('Split :event into tracks, each with its own check-in window.', ['event' => $event->title]) }}
            </flux:subheading>
        </div>

        <flux:button variant="ghost" icon="qr-code" :href="route('events.attendees', $event)" wire:navigate>
            {{ __('Scan attendance') }}
        </flux:button>
    </div>

    <flux:callout variant="secondary" icon="information-circle">
        <flux:callout.text>
            {{ __('Attendees use the same QR ticket for every session. Officers pick the session, and the certificate requires every session marked required.') }}
        </flux:callout.text>
    </flux:callout>

    <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_22rem]">
        <section class="space-y-4">
            <div class="flex items-center justify-between gap-3">
                <flux:heading level="2">{{ __('Schedule') }}</flux:heading>

                @if ($this->sessions->isNotEmpty())
                    <flux:text size="sm" class="text-zinc-500">
                        {{ __(':count sessions', ['count' => $this->sessions->count()]) }}
                    </flux:text>
                @endif
            </div>

            <div class="space-y-3">
                @forelse ($this->sessions as $session)
                    <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700" wire:key="session-{{ $session->id }}">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="space-y-1">
                                <div class="flex flex-wrap items-center gap-2">
                                    <flux:heading size="sm">{{ $session->title }}</flux:heading>

                                    <flux:badge :color="$session->is_required ? 'blue' : 'zinc'" size="sm">
                                        {{ $session->is_required ? __('Required') : __('Optional') }}
                                    </flux:badge>

                                    @if ($session->checkInIsOpen())
                                        <flux:badge color="green" size="sm">{{ __('Check-in open') }}</flux:badge>
                                    @endif
                                </div>

                                <flux:text size="sm">
                                    {{ $session->starts_at->format('D, M j, g:i A') }}
                                    @if ($session->ends_at)
                                        – {{ $session->ends_at->format('g:i A') }}
                                    @endif
                                    · {{ $session->effectiveVenue() }}
                                </flux:text>

                                <flux:text size="sm" class="text-zinc-500">
                                    {{ __(':attended of :total attendees checked in', [
                                        'attended' => $session->attendance_count,
                                        'total' => $this->attendeeCount,
                                    ]) }}
                                </flux:text>
                            </div>

                            <div class="flex gap-2">
                                <flux:button size="sm" variant="ghost" icon="pencil-square" wire:click="edit({{ $session->id }})">
                                    {{ __('Edit') }}
                                </flux:button>

                                <flux:button
                                    size="sm"
                                    variant="ghost"
                                    icon="trash"
                                    wire:click="delete({{ $session->id }})"
                                    wire:confirm="{{ __('Delete this session and its attendance records?') }}"
                                />
                            </div>
                        </div>
                    </div>
                @empty
                    <flux:callout variant="secondary" icon="calendar-days">
                        <flux:callout.text>
                            {{ __('No sessions yet. Without sessions the event uses a single check-in window.') }}
                        </flux:callout.text>
                    </flux:callout>
                @endforelse
            </div>
        </section>

        <aside>
            <form wire:submit="save" class="space-y-4 rounded-xl border border-zinc-200 p-5 dark:border-zinc-700">
                <div class="flex items-center justify-between gap-2">
                    <flux:heading level="2">
                        {{ $editingId === null ? __('Add session') : __('Edit session') }}
                    </flux:heading>

                    @if ($editingId !== null)
                        <flux:button size="sm" variant="ghost" wire:click="startCreate">
                            {{ __('Cancel') }}
                        </flux:button>
                    @endif
                </div>

                <flux:input wire:model="title" :label="__('Title')" maxlength="120" required />

                <div class="grid gap-3 sm:grid-cols-2">
                    <flux:input wire:model="startsAt" :label="__('Starts')" type="datetime-local" required />
                    <flux:input wire:model="endsAt" :label="__('Ends')" type="datetime-local" />
                </div>

                <flux:input wire:model="venue" :label="__('Venue')" :description="__('Leave blank to use the event venue.')" maxlength="255" />

                <flux:input wire:model="sortOrder" :label="__('Sort order')" type="number" min="0" max="999" />

                <flux:checkbox
                    wire:model="isRequired"
                    :label="__('Required for the certificate')"
                    :description="__('Uncheck for optional sessions such as open workshops.')"
                />

                <flux:button type="submit" variant="primary" icon="check" class="w-full">
                    {{ $editingId === null ? __('Add session') : __('Save session') }}
                </flux:button>

                <flux:text size="sm" class="text-zinc-500">
                    {{ __('Check-in opens one hour before a session starts and closes when it ends, or four hours after it starts when no end time is set.') }}
                </flux:text>
            </form>
        </aside>
    </div>
</div>
