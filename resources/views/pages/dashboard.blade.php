<?php

use App\Enums\EventStatus;
use App\Enums\UserRole;
use App\Models\Department;
use App\Models\Event;
use App\Models\Registration;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Dashboard')] class extends Component {
    /**
     * The counters shown at the top of the dashboard, tailored to the role.
     *
     * @return array<int, array{label: string, value: int, icon: string}>
     */
    #[Computed]
    public function stats(): array
    {
        $user = Auth::user();

        if ($user->isAdmin()) {
            return [
                ['label' => __('Pending approval'), 'value' => Event::query()->pending()->count(), 'icon' => 'clock'],
                ['label' => __('Published events'), 'value' => Event::query()->published()->count(), 'icon' => 'calendar-days'],
                ['label' => __('Students'), 'value' => Student::query()->count(), 'icon' => 'academic-cap'],
                ['label' => __('Active accounts'), 'value' => User::query()->where('is_active', true)->count(), 'icon' => 'users'],
            ];
        }

        if ($user->hasRole(UserRole::Organizer)) {
            $owned = Event::query()->where('organizer_id', $user->id);

            return [
                ['label' => __('My drafts'), 'value' => (clone $owned)->where('status', EventStatus::Draft)->count(), 'icon' => 'pencil-square'],
                ['label' => __('Pending approval'), 'value' => (clone $owned)->where('status', EventStatus::Pending)->count(), 'icon' => 'clock'],
                ['label' => __('Published'), 'value' => (clone $owned)->where('status', EventStatus::Published)->count(), 'icon' => 'calendar-days'],
                ['label' => __('Rejected'), 'value' => (clone $owned)->where('status', EventStatus::Rejected)->count(), 'icon' => 'exclamation-triangle'],
            ];
        }

        if ($user->hasRole(UserRole::Officer)) {
            return [
                ['label' => __('Assigned events'), 'value' => $user->officerEvents()->count(), 'icon' => 'clipboard-document-check'],
                ['label' => __('Upcoming duty'), 'value' => $user->officerEvents()->published()->where('starts_at', '>=', now())->count(), 'icon' => 'calendar-days'],
                ['label' => __('On your events'), 'value' => Registration::query()->whereHas('event', fn ($query) => $query->whereHas('officers', fn ($query) => $query->whereKey($user->id)))->active()->count(), 'icon' => 'users'],
                ['label' => __('Check-ins handled'), 'value' => Registration::query()->where('checked_in_by', $user->id)->checkedIn()->count(), 'icon' => 'qr-code'],
            ];
        }

        $registrations = Registration::query()->where('user_id', $user->id);

        return [
            ['label' => __('My registrations'), 'value' => (clone $registrations)->active()->count(), 'icon' => 'qr-code'],
            ['label' => __('Upcoming'), 'value' => (clone $registrations)->active()->whereHas('event', fn ($query) => $query->published()->where('starts_at', '>=', now()))->count(), 'icon' => 'calendar-days'],
            ['label' => __('Checked in'), 'value' => (clone $registrations)->checkedIn()->count(), 'icon' => 'check-circle'],
            ['label' => __('Open events'), 'value' => Event::query()->published()->where('starts_at', '>=', now())->count(), 'icon' => 'sparkles'],
        ];
    }

    /**
     * The soonest published events.
     *
     * @return Collection<int, Event>
     */
    #[Computed]
    public function upcomingEvents(): Collection
    {
        return Event::query()
            ->published()
            ->where('starts_at', '>=', now())
            ->with(['registrations' => fn ($query) => $query->where('user_id', Auth::id())])
            ->withCount(['registrations as registered_count' => fn ($query) => $query->active()])
            ->orderBy('starts_at')
            ->limit(5)
            ->get();
    }
}; ?>

<div class="flex w-full flex-1 flex-col gap-6">
    <div>
        <flux:heading level="1">{{ __('Welcome back, :name', ['name' => auth()->user()->name]) }}</flux:heading>
        <flux:subheading>{{ auth()->user()->role->label() }}</flux:subheading>
    </div>

    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        @foreach ($this->stats as $stat)
            <div class="rounded-xl border border-zinc-200 p-5 dark:border-zinc-700">
                <div class="flex items-center gap-3">
                    <flux:icon :icon="$stat['icon']" class="size-5 text-zinc-400" />

                    <flux:text size="sm">{{ $stat['label'] }}</flux:text>
                </div>

                <div class="mt-2 text-3xl font-semibold text-zinc-900 dark:text-zinc-100">
                    {{ $stat['value'] }}
                </div>
            </div>
        @endforeach
    </div>

    <section class="space-y-4">
        <flux:heading level="2">{{ __('Upcoming events') }}</flux:heading>

        {{-- Cards on small screens, table on larger screens. --}}
        <div class="space-y-3 md:hidden">
            @forelse ($this->upcomingEvents as $event)
                <div wire:key="upcoming-mobile-{{ $event->id }}" class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="font-medium">{{ $event->title }}</span>

                        @php($registration = $event->registrations->first())

                        @if ($registration && ! auth()->user()->hasRole(UserRole::Student))
                            <flux:badge :color="$registration->status->color()" size="sm">
                                {{ $registration->status->label() }}
                            </flux:badge>
                        @endif
                    </div>

                    <div class="mt-3 space-y-1 text-sm text-zinc-500 dark:text-zinc-400">
                        <div>{{ $event->starts_at->format('M j, Y g:i A') }}</div>
                        <div>{{ $event->venue }}</div>
                        <div>{{ __('Registered') }}: {{ $event->registered_count }}</div>
                    </div>

                    <div class="mt-4">
                        @if ($event->canManageAttendance(auth()->user()))
                            <flux:button size="sm" icon="qr-code" :href="route('events.attendees', $event)" wire:navigate>
                                {{ __('Attendees') }}
                            </flux:button>
                        @else
                            <flux:button size="sm" variant="ghost" :href="route('events.show', $event)" wire:navigate>
                                {{ __('View') }}
                            </flux:button>
                        @endif
                    </div>
                </div>
            @empty
                <flux:text>{{ __('No published events are scheduled yet.') }}</flux:text>
            @endforelse
        </div>

        <div class="hidden md:block">
            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('Event') }}</flux:table.column>
                    <flux:table.column>{{ __('Starts') }}</flux:table.column>
                    <flux:table.column>{{ __('Venue') }}</flux:table.column>
                    <flux:table.column>{{ __('Registered') }}</flux:table.column>
                    <flux:table.column />
                </flux:table.columns>

                <flux:table.rows>
                    @forelse ($this->upcomingEvents as $event)
                        <flux:table.row :key="$event->id">
                            <flux:table.cell>
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="font-medium">{{ $event->title }}</span>

                                    @php($registration = $event->registrations->first())

                                    @if ($registration && ! auth()->user()->hasRole(UserRole::Student))
                                        <flux:badge :color="$registration->status->color()" size="sm">
                                            {{ $registration->status->label() }}
                                        </flux:badge>
                                    @endif
                                </div>
                            </flux:table.cell>
                            <flux:table.cell>{{ $event->starts_at->format('M j, Y g:i A') }}</flux:table.cell>
                            <flux:table.cell>{{ $event->venue }}</flux:table.cell>
                            <flux:table.cell>{{ $event->registered_count }}</flux:table.cell>
                            <flux:table.cell class="text-end">
                                @if ($event->canManageAttendance(auth()->user()))
                                    <flux:button size="sm" icon="qr-code" :href="route('events.attendees', $event)" wire:navigate>
                                        {{ __('Attendees') }}
                                    </flux:button>
                                @else
                                    <flux:button size="sm" variant="ghost" :href="route('events.show', $event)" wire:navigate>
                                        {{ __('View') }}
                                    </flux:button>
                                @endif
                            </flux:table.cell>
                        </flux:table.row>
                    @empty
                        <flux:table.row>
                            <flux:table.cell colspan="5">
                                <flux:text>{{ __('No published events are scheduled yet.') }}</flux:text>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforelse
                </flux:table.rows>
            </flux:table>
        </div>
    </section>
</div>
