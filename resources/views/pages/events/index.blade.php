<?php

use App\Enums\EventStatus;
use App\Models\AuditLog;
use App\Models\Event;
use Flux\Flux;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Events')] class extends Component {
    public function mount(): void
    {
        if ($message = session('event_saved')) {
            Flux::toast(variant: 'success', text: $message);
        }
    }

    /**
     * The events the current user may manage.
     *
     * @return Collection<int, Event>
     */
    #[Computed]
    public function events(): Collection
    {
        return Event::query()
            ->when(! Auth::user()->isAdmin(), fn ($query) => $query->where('organizer_id', Auth::id()))
            ->with(['organizer', 'officers'])
            ->withCount([
                'registrations as registered_count' => fn ($query) => $query->active(),
                'registrations as checked_in_count' => fn ($query) => $query->checkedIn(),
            ])
            ->orderByDesc('starts_at')
            ->get();
    }

    public function submitForApproval(int $eventId): void
    {
        $event = Event::query()->findOrFail($eventId);

        abort_unless($event->isManagedBy(Auth::user()), 403);

        if (! $event->status->isEditable()) {
            Flux::toast(variant: 'danger', text: __('This event can no longer be submitted.'));

            return;
        }

        $event->update([
            'status' => EventStatus::Pending,
            'submitted_at' => Carbon::now(),
            'rejection_reason' => null,
        ]);

        AuditLog::record('event.submitted', "Submitted event {$event->title} for approval.", $event);

        unset($this->events);

        Flux::toast(variant: 'success', text: __('Event submitted for approval.'));
    }

    public function delete(int $eventId): void
    {
        $event = Event::query()->findOrFail($eventId);

        abort_unless($event->isManagedBy(Auth::user()), 403);

        if ($event->status !== EventStatus::Draft) {
            Flux::toast(variant: 'danger', text: __('Only drafts can be deleted.'));

            return;
        }

        AuditLog::record('event.deleted', "Deleted draft event {$event->title}.", $event);

        $event->delete();

        unset($this->events);

        Flux::toast(variant: 'success', text: __('Draft deleted.'));
    }
}; ?>

<div class="flex w-full flex-1 flex-col gap-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading level="1">{{ __('Events') }}</flux:heading>
            <flux:subheading>{{ __('Draft, submit, and track the events you are organizing.') }}</flux:subheading>
        </div>

        <flux:button variant="primary" icon="plus" :href="route('events.create')" wire:navigate>
            {{ __('New event') }}
        </flux:button>
    </div>

    <flux:table>
        <flux:table.columns>
            <flux:table.column>{{ __('Event') }}</flux:table.column>
            <flux:table.column>{{ __('Schedule') }}</flux:table.column>
            <flux:table.column>{{ __('Venue') }}</flux:table.column>
            <flux:table.column>{{ __('Registered') }}</flux:table.column>
            <flux:table.column>{{ __('Status') }}</flux:table.column>
            <flux:table.column />
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($this->events as $event)
                <flux:table.row :key="$event->id">
                    <flux:table.cell>
                        <div class="grid">
                            <span class="font-medium">{{ $event->title }}</span>

                            @if ($event->status === EventStatus::Rejected && $event->rejection_reason)
                                <flux:text size="sm" class="text-red-600 dark:text-red-400">
                                    {{ __('Rejected:') }} {{ $event->rejection_reason }}
                                </flux:text>
                            @else
                                <flux:text size="sm">{{ $event->organizer->name }}</flux:text>
                            @endif
                        </div>
                    </flux:table.cell>

                    <flux:table.cell>{{ $event->starts_at->format('M j, Y g:i A') }}</flux:table.cell>
                    <flux:table.cell>{{ $event->venue }}</flux:table.cell>

                    <flux:table.cell>
                        {{ $event->registered_count }}

                        @if ($event->checked_in_count > 0)
                            <flux:text size="sm">
                                {{ __(':count checked in', ['count' => $event->checked_in_count]) }}
                            </flux:text>
                        @endif
                    </flux:table.cell>

                    <flux:table.cell>
                        <flux:badge :color="$event->status->color()" size="sm">
                            {{ $event->status->label() }}
                        </flux:badge>
                    </flux:table.cell>

                    <flux:table.cell class="text-end">
                        @if ($event->status === EventStatus::Published)
                            <flux:button size="sm" icon="qr-code" :href="route('events.attendees', $event)" wire:navigate>
                                {{ __('Attendees') }}
                            </flux:button>
                        @endif

                        @if ($event->isEditable(auth()->user()))
                            <flux:button size="sm" variant="ghost" icon="pencil-square" :href="route('events.edit', $event)" wire:navigate>
                                {{ __('Edit') }}
                            </flux:button>
                        @endif

                        @if ($event->status->isEditable())
                            <flux:button size="sm" variant="primary" wire:click="submitForApproval({{ $event->id }})">
                                {{ __('Submit') }}
                            </flux:button>
                        @endif

                        @if ($event->status === EventStatus::Draft)
                            <flux:button size="sm" variant="ghost" wire:click="delete({{ $event->id }})" wire:confirm="{{ __('Delete this draft?') }}">
                                {{ __('Delete') }}
                            </flux:button>
                        @endif

                        @if (! $event->isEditable(auth()->user()) && $event->status !== EventStatus::Draft)
                            <flux:text size="sm">{{ __('Locked while under review or published.') }}</flux:text>
                        @endif
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="6">
                        <flux:text>{{ __('You have not created any events yet.') }}</flux:text>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</div>
