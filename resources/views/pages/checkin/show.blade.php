<?php

use App\Models\AuditLog;
use App\Models\EventSession;
use App\Models\Registration;
use App\Support\CheckInThrottle;
use App\Support\SessionCheckIn;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Check in attendee')] class extends Component {
    #[Locked]
    public Registration $registration;

    public ?int $sessionId = null;

    public function mount(string $token): void
    {
        $registration = Registration::query()
            ->with(['event', 'user.student', 'sessionAttendance'])
            ->where('qr_token', $token)
            ->firstOrFail();

        abort_unless($registration->event->canManageAttendance(Auth::user()), 403);

        $this->registration = $registration;
        $this->sessionId = $this->defaultSessionId();
    }

    /**
     * The sessions of the event, with their attendance totals.
     *
     * @return Collection<int, EventSession>
     */
    #[Computed]
    public function sessions(): Collection
    {
        return $this->registration->event->sessions()->withCount('attendance')->get();
    }

    #[Computed]
    public function selectedSession(): ?EventSession
    {
        if ($this->sessionId === null) {
            return null;
        }

        return $this->sessions->firstWhere('id', $this->sessionId);
    }

    /**
     * The session IDs this attendee already attended.
     *
     * @return array<int, int>
     */
    #[Computed]
    public function attendedSessionIds(): array
    {
        return $this->registration->sessionAttendance->pluck('event_session_id')->all();
    }

    private function defaultSessionId(): ?int
    {
        $sessions = $this->registration->event->sessions()->get();

        if ($sessions->isEmpty()) {
            return null;
        }

        $open = $sessions->first(fn (EventSession $session): bool => $session->checkInIsOpen());

        if ($open !== null) {
            return $open->id;
        }

        $upcoming = $sessions->first(fn (EventSession $session): bool => $session->starts_at->isFuture());

        return ($upcoming ?? $sessions->last())->id;
    }

    public function checkIn(): void
    {
        abort_unless($this->registration->event->canManageAttendance(Auth::user()), 403);

        if (! CheckInThrottle::manual(Auth::user())) {
            Flux::toast(variant: 'danger', text: __('Too many check-in attempts. Wait a minute and try again.'));

            return;
        }

        $name = $this->registration->user->name;
        $session = $this->selectedSession();

        if ($this->sessions->isNotEmpty() && $session === null) {
            Flux::toast(variant: 'danger', text: __('Choose a session before checking in.'));

            return;
        }

        if (! $this->registration->isActive()) {
            Flux::toast(variant: 'danger', text: __('This registration is not active.'));

            return;
        }

        if ($session !== null) {
            if (in_array($session->id, $this->attendedSessionIds, true)) {
                Flux::toast(variant: 'warning', text: __(':name is already checked in to :session.', [
                    'name' => $name,
                    'session' => $session->title,
                ]));

                return;
            }

            if (! $session->checkInIsOpen()) {
                Flux::toast(variant: 'danger', text: __('Check-in is closed for this session. Use the event attendee list to override.'));

                return;
            }

            app(SessionCheckIn::class)->record($session, $this->registration, Auth::user(), 'qr');

            $this->registration->refresh()->load('sessionAttendance');
            unset($this->sessions, $this->attendedSessionIds);

            Flux::toast(variant: 'success', text: __(':name is checked in to :session.', [
                'name' => $name,
                'session' => $session->title,
            ]));

            return;
        }

        if ($this->registration->isCheckedIn()) {
            Flux::toast(variant: 'warning', text: __(':name is already checked in.', ['name' => $name]));

            return;
        }

        if (! $this->registration->event->checkInIsOpen()) {
            Flux::toast(variant: 'danger', text: __('Check-in is closed. Use the event attendee list to override.'));

            return;
        }

        $this->registration->checkIn(Auth::user(), 'qr');

        AuditLog::record(
            'registration.checked_in',
            "{$name} checked in to {$this->registration->event->title} via QR link.",
            $this->registration,
            ['method' => 'qr'],
        );

        $this->registration->refresh();

        Flux::toast(variant: 'success', text: __(':name is checked in.', ['name' => $name]));
    }
}; ?>

<div class="flex w-full flex-1 flex-col gap-6">
    <div>
        <flux:button size="sm" variant="ghost" icon="arrow-left" :href="route('events.attendees', $registration->event)" wire:navigate>
            {{ __('Back to attendees') }}
        </flux:button>
    </div>

    <div class="mx-auto w-full max-w-xl space-y-6 rounded-xl border border-zinc-200 p-6 dark:border-zinc-700">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <flux:heading level="1">{{ __('Check in attendee') }}</flux:heading>
                <flux:subheading>{{ $registration->event->title }}</flux:subheading>
            </div>

            <flux:badge :color="$registration->status->color()" size="sm">
                {{ $registration->status->label() }}
            </flux:badge>
        </div>

        <div class="rounded-lg bg-zinc-50 p-4 dark:bg-zinc-900">
            <flux:heading size="sm">{{ $registration->user->name }}</flux:heading>

            <flux:text size="sm" class="mt-1">
                @if ($registration->user->student)
                    {{ __('Student no. :number', ['number' => $registration->user->student->student_no]) }}
                    @if ($registration->user->student->department)
                        · {{ $registration->user->student->department->code }}
                    @endif
                @else
                    {{ $registration->user->email }}
                @endif
            </flux:text>
        </div>

        @if ($this->sessions->isNotEmpty())
            <flux:select wire:model.live="sessionId" :label="__('Checking in to')">
                @foreach ($this->sessions as $session)
                    <flux:select.option :value="$session->id">
                        {{ $session->title }} · {{ $session->starts_at->format('M j, g:i A') }}
                        {{ $session->is_required ? __('(required)') : __('(optional)') }}
                    </flux:select.option>
                @endforeach
            </flux:select>
        @endif

        <div class="grid gap-3 text-sm sm:grid-cols-2">
            <div>
                <flux:text size="sm">{{ __('Schedule') }}</flux:text>
                <flux:text>
                    @if ($this->selectedSession !== null)
                        {{ $this->selectedSession->starts_at->format('M j, Y g:i A') }}
                        @if ($this->selectedSession->ends_at)
                            – {{ $this->selectedSession->ends_at->format('g:i A') }}
                        @endif
                    @else
                        {{ $registration->event->starts_at->format('M j, Y g:i A') }}
                    @endif
                </flux:text>
            </div>

            <div>
                <flux:text size="sm">{{ __('Venue') }}</flux:text>
                <flux:text>{{ $this->selectedSession?->effectiveVenue() ?? $registration->event->venue }}</flux:text>
            </div>

            <div>
                <flux:text size="sm">{{ __('Check-in window') }}</flux:text>
                <flux:text>
                    @if ($this->selectedSession !== null)
                        {{ $this->selectedSession->checkInOpensAt()->format('g:i A') }} – {{ $this->selectedSession->checkInClosesAt()->format('g:i A') }}
                    @else
                        {{ $registration->event->checkInOpensAt()->format('g:i A') }} – {{ $registration->event->checkInClosesAt()->format('g:i A') }}
                    @endif
                </flux:text>
            </div>

            <div>
                <flux:text size="sm">{{ __('Registration') }}</flux:text>
                <flux:text>{{ $registration->registered_at->format('M j, Y g:i A') }}</flux:text>
            </div>
        </div>

        @if ($this->sessions->isNotEmpty())
            @if ($this->selectedSession === null)
                <flux:callout variant="warning" icon="clock">
                    <flux:callout.text>{{ __('Choose a session to check this attendee in.') }}</flux:callout.text>
                </flux:callout>
            @elseif (in_array($this->selectedSession->id, $this->attendedSessionIds, true))
                <flux:callout variant="success" icon="check-circle">
                    <flux:callout.text>
                        {{ __('Already checked in to :session.', ['session' => $this->selectedSession->title]) }}
                    </flux:callout.text>
                </flux:callout>
            @elseif (! $registration->isActive())
                <flux:callout variant="danger" icon="x-circle">
                    <flux:callout.text>{{ __('This registration is not active and cannot be checked in.') }}</flux:callout.text>
                </flux:callout>
            @elseif (! $this->selectedSession->checkInIsOpen())
                <flux:callout variant="warning" icon="clock">
                    <flux:callout.text>
                        {{ __('Check-in is closed for this session. You can still check the attendee in from the attendee list with a reason.') }}
                    </flux:callout.text>
                </flux:callout>
            @else
                <flux:button variant="primary" class="w-full" icon="check" wire:click="checkIn">
                    {{ __('Confirm check-in') }}
                </flux:button>
            @endif
        @elseif ($registration->isCheckedIn())
            <flux:callout variant="success" icon="check-circle">
                <flux:callout.text>
                    {{ __('Checked in at :time by :name.', [
                        'time' => $registration->checked_in_at?->format('M j, Y g:i A'),
                        'name' => $registration->checkedInBy?->name ?? __('an officer'),
                    ]) }}
                </flux:callout.text>
            </flux:callout>
        @elseif (! $registration->isActive())
            <flux:callout variant="danger" icon="x-circle">
                <flux:callout.text>{{ __('This registration is not active and cannot be checked in.') }}</flux:callout.text>
            </flux:callout>
        @elseif (! $registration->event->checkInIsOpen())
            <flux:callout variant="warning" icon="clock">
                <flux:callout.text>
                    {{ __('Check-in is currently closed. You can still check the attendee in from the attendee list with a reason.') }}
                </flux:callout.text>
            </flux:callout>
        @else
            <flux:button variant="primary" class="w-full" icon="check" wire:click="checkIn">
                {{ __('Confirm check-in') }}
            </flux:button>
        @endif
    </div>
</div>
