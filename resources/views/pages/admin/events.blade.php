<?php

use App\Enums\EventStatus;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\User;
use App\Notifications\EventApproved;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Event approval')] class extends Component {
    use WithPagination;

    public ?int $rejectingId = null;

    public string $rejectionReason = '';

    /**
     * @return Collection<int, Event>
     */
    #[Computed]
    public function pendingEvents(): Collection
    {
        return Event::query()
            ->pending()
            ->with('organizer')
            ->orderBy('submitted_at')
            ->get();
    }

    /**
     * Every event, newest schedule first.
     */
    #[Computed]
    public function events(): LengthAwarePaginator
    {
        return Event::query()
            ->with(['organizer', 'approver'])
            ->latest('starts_at')
            ->paginate(10);
    }

    public function approve(int $eventId): void
    {
        $event = Event::query()->findOrFail($eventId);

        if (! $event->status->isPending()) {
            Flux::toast(variant: 'danger', text: __('This event is not waiting for approval.'));

            return;
        }

        $event->update([
            'status' => EventStatus::Published,
            'approved_by' => Auth::id(),
            'approved_at' => Carbon::now(),
            'rejection_reason' => null,
        ]);

        AuditLog::record('event.approved', "Approved event {$event->title}.", $event);

        // Notify all students about the newly published event
        $students = User::query()
            ->where('role', UserRole::Student)
            ->where('is_active', true)
            ->get();

        if ($students->isNotEmpty()) {
            $notification = new EventApproved($event);

            $students->chunk(500)->each(
                fn ($chunk) => Notification::sendNow($chunk, $notification, ['database'])
            );

            Notification::send($students, $notification);
        }

        unset($this->pendingEvents, $this->events);

        Flux::toast(variant: 'success', text: __('Event approved, published, and students notified.'));
    }

    public function openReject(int $eventId): void
    {
        $event = Event::query()->findOrFail($eventId);

        $this->resetValidation();
        $this->rejectingId = $event->id;
        $this->rejectionReason = '';

        Flux::modal('reject-event')->show();
    }

    public function reject(): void
    {
        if ($this->rejectingId === null) {
            return;
        }

        $event = Event::query()->findOrFail($this->rejectingId);

        $validated = $this->validate([
            'rejectionReason' => ['required', 'string', 'max:1000'],
        ]);

        $event->update([
            'status' => EventStatus::Rejected,
            'rejection_reason' => $validated['rejectionReason'],
            'approved_by' => null,
            'approved_at' => null,
        ]);

        AuditLog::record('event.rejected', "Rejected event {$event->title}.", $event, [
            'reason' => $validated['rejectionReason'],
        ]);

        $this->rejectingId = null;
        $this->rejectionReason = '';

        unset($this->pendingEvents, $this->events);

        Flux::modal('reject-event')->close();

        Flux::toast(variant: 'success', text: __('Event rejected and returned to the organizer.'));
    }
}; ?>

<div class="flex w-full flex-1 flex-col gap-8">
    <div>
        <flux:heading level="1">{{ __('Event approval') }}</flux:heading>
        <flux:subheading>{{ __('Review submitted events before they become visible to students.') }}</flux:subheading>
    </div>

    <section class="space-y-4">
        <div class="flex items-center gap-3">
            <flux:heading level="2">{{ __('Waiting for approval') }}</flux:heading>

            <flux:badge :color="$this->pendingEvents->count() > 0 ? 'amber' : 'zinc'" size="sm">
                {{ $this->pendingEvents->count() }}
            </flux:badge>
        </div>

        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Event') }}</flux:table.column>
                <flux:table.column>{{ __('Organizer') }}</flux:table.column>
                <flux:table.column>{{ __('Schedule') }}</flux:table.column>
                <flux:table.column>{{ __('Venue') }}</flux:table.column>
                <flux:table.column />
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->pendingEvents as $event)
                    <flux:table.row :key="$event->id">
                        <flux:table.cell class="font-medium">{{ $event->title }}</flux:table.cell>
                        <flux:table.cell>{{ $event->organizer->name }}</flux:table.cell>
                        <flux:table.cell>{{ $event->starts_at->format('M j, Y g:i A') }}</flux:table.cell>
                        <flux:table.cell>{{ $event->venue }}</flux:table.cell>
                        <flux:table.cell class="text-end">
                            <flux:button size="sm" variant="primary" wire:click="approve({{ $event->id }})">
                                {{ __('Approve') }}
                            </flux:button>

                            <flux:button size="sm" variant="danger" wire:click="openReject({{ $event->id }})">
                                {{ __('Reject') }}
                            </flux:button>
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="5">
                            <flux:text>{{ __('Nothing to review right now.') }}</flux:text>
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </section>

    <section class="space-y-4">
        <flux:heading level="2">{{ __('All events') }}</flux:heading>

        <flux:table :paginate="$this->events">
            <flux:table.columns>
                <flux:table.column>{{ __('Event') }}</flux:table.column>
                <flux:table.column>{{ __('Organizer') }}</flux:table.column>
                <flux:table.column>{{ __('Starts') }}</flux:table.column>
                <flux:table.column>{{ __('Status') }}</flux:table.column>
                <flux:table.column>{{ __('Approved by') }}</flux:table.column>
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->events as $event)
                    <flux:table.row :key="$event->id">
                        <flux:table.cell class="font-medium">{{ $event->title }}</flux:table.cell>
                        <flux:table.cell>{{ $event->organizer->name }}</flux:table.cell>
                        <flux:table.cell>{{ $event->starts_at->format('M j, Y g:i A') }}</flux:table.cell>
                        <flux:table.cell>
                            <flux:badge :color="$event->status->color()" size="sm">
                                {{ $event->status->label() }}
                            </flux:badge>
                        </flux:table.cell>
                        <flux:table.cell>{{ $event->approver?->name ?? '—' }}</flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="5">
                            <flux:text>{{ __('No events have been created yet.') }}</flux:text>
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </section>

    <flux:modal name="reject-event" class="md:w-96">
        <form wire:submit="reject" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Reject event') }}</flux:heading>
                <flux:subheading>{{ __('The organizer will see this reason and can submit again.') }}</flux:subheading>
            </div>

            <flux:textarea wire:model="rejectionReason" :label="__('Reason')" rows="4" required />

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button variant="danger" type="submit">{{ __('Reject event') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
