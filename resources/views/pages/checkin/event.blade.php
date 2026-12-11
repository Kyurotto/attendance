<?php

use App\Enums\RegistrationStatus;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\EventSession;
use App\Models\Registration;
use App\Support\SessionCheckIn;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Event check-in')] class extends Component {
    #[Locked]
    public Event $event;

    #[Locked]
    public ?EventSession $session = null;

    /**
     * One of: success, already, error.
     */
    public string $status = 'success';

    public string $message = '';

    public function mount(Event $event): void
    {
        $user = Auth::user();

        abort_unless($event->isVisibleTo($user), 403);

        $this->event = $event;

        if ($event->hasSessions()) {
            $session = $event->sessions()->find(request()->integer('session'));

            if ($session === null) {
                $this->deny(__('This link is not linked to a session. Ask the officer to show the QR code again.'));

                return;
            }

            $this->session = $session;
        }

        $registration = $event->registrations()
            ->where('user_id', $user->id)
            ->first();

        $walkIn = $registration === null;

        if ($walkIn) {
            if (! $event->hasCapacity()) {
                $this->deny(__('This event is already at capacity. Ask the officer to check you in.'));

                return;
            }

            $registration = $event->registrations()->create([
                'user_id' => $user->id,
                'status' => RegistrationStatus::Registered,
                'registered_at' => now(),
            ]);
        } elseif (! $registration->isActive()) {
            $registration->update(['status' => RegistrationStatus::Registered]);
        }

        if ($this->session !== null) {
            $this->checkInToSession($registration, $walkIn);

            return;
        }

        $this->checkInToEvent($registration, $walkIn);
    }

    private function checkInToSession(Registration $registration, bool $walkIn): void
    {
        $attendance = $registration->sessionAttendance()
            ->where('event_session_id', $this->session->id)
            ->first();

        if ($attendance !== null) {
            $this->already(__('You were already checked in to :session at :time.', [
                'session' => $this->session->title,
                'time' => $attendance->checked_in_at?->format('g:i A'),
            ]));

            return;
        }

        // Walk-ins skip the window: door staff register them on the spot.
        if (! $walkIn && ! $this->session->checkInIsOpen()) {
            $this->deny(__('Check-in is closed for :session. Ask the officer to check you in.', [
                'session' => $this->session->title,
            ]));

            return;
        }

        $recorded = app(SessionCheckIn::class)->record(
            $this->session,
            $registration,
            Auth::user(),
            'qr',
            $walkIn ? __('Self check-in (walk-in).') : null,
        );

        if (! $recorded) {
            $this->already(__('You are already checked in.'));

            return;
        }

        if ($walkIn) {
            $this->recordWalkIn($registration);
        }

        $this->confirm(__('You are checked in to :session.', ['session' => $this->session->title]));
    }

    private function checkInToEvent(Registration $registration, bool $walkIn): void
    {
        if ($registration->isCheckedIn()) {
            $this->already(__('You were already checked in at :time.', [
                'time' => $registration->checked_in_at?->format('g:i A'),
            ]));

            return;
        }

        if (! $walkIn && ! $this->event->checkInIsOpen()) {
            $this->deny(__('Check-in is closed right now. Ask the officer to check you in.'));

            return;
        }

        $registration->checkIn(Auth::user(), 'qr', $walkIn ? __('Self check-in (walk-in).') : null);

        if ($walkIn) {
            $this->recordWalkIn($registration);
        } else {
            AuditLog::record(
                'registration.checked_in',
                "{$registration->user->name} checked in to {$this->event->title} via the event QR code.",
                $registration,
                ['method' => 'qr', 'self' => true],
            );
        }

        $this->confirm(__('You are checked in.'));
    }

    private function recordWalkIn(Registration $registration): void
    {
        AuditLog::record(
            'registration.walk_in',
            "{$registration->user->name} checked in as a self-service walk-in for {$this->event->title}.",
            $registration,
            [
                'method' => 'qr',
                'self' => true,
                'session_id' => $this->session?->id,
                'session' => $this->session?->title,
            ],
        );
    }

    private function confirm(string $message): void
    {
        $this->status = 'success';
        $this->message = $message;
    }

    private function already(string $message): void
    {
        $this->status = 'already';
        $this->message = $message;
    }

    private function deny(string $message): void
    {
        $this->status = 'error';
        $this->message = $message;
    }
}; ?>

<div class="flex w-full flex-1 flex-col gap-6">
    <div>
        <flux:button size="sm" variant="ghost" icon="arrow-left" :href="route('registrations.index')" wire:navigate>
            {{ __('My registrations') }}
        </flux:button>
    </div>

    <div class="mx-auto w-full max-w-xl space-y-6 rounded-xl border border-zinc-200 p-6 dark:border-zinc-700">
        <div>
            <flux:heading level="1">{{ __('Event check-in') }}</flux:heading>
            <flux:subheading>{{ $event->title }}</flux:subheading>
        </div>

        @if ($status === 'success')
            <flux:callout variant="success" icon="check-circle">
                <flux:callout.heading>{{ __('Attendance recorded') }}</flux:callout.heading>
                <flux:callout.text>{{ $message }}</flux:callout.text>
            </flux:callout>
        @elseif ($status === 'already')
            <flux:callout variant="warning" icon="information-circle">
                <flux:callout.heading>{{ __('Already checked in') }}</flux:callout.heading>
                <flux:callout.text>{{ $message }}</flux:callout.text>
            </flux:callout>
        @else
            <flux:callout variant="danger" icon="x-circle">
                <flux:callout.heading>{{ __('Check-in failed') }}</flux:callout.heading>
                <flux:callout.text>{{ $message }}</flux:callout.text>
            </flux:callout>
        @endif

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

        <div class="grid gap-3 text-sm sm:grid-cols-2">
            <div>
                <flux:text size="sm">{{ __('Schedule') }}</flux:text>
                <flux:text>
                    @if ($session !== null)
                        {{ $session->starts_at->format('M j, Y g:i A') }}
                        @if ($session->ends_at)
                            – {{ $session->ends_at->format('g:i A') }}
                        @endif
                    @else
                        {{ $event->starts_at->format('M j, Y g:i A') }}
                        @if ($event->ends_at)
                            – {{ $event->ends_at->format('g:i A') }}
                        @endif
                    @endif
                </flux:text>
            </div>

            <div>
                <flux:text size="sm">{{ __('Venue') }}</flux:text>
                <flux:text>{{ $session?->effectiveVenue() ?? $event->venue }}</flux:text>
            </div>

            @if ($session !== null)
                <div>
                    <flux:text size="sm">{{ __('Session') }}</flux:text>
                    <flux:text>{{ $session->title }}</flux:text>
                </div>
            @endif

            <div>
                <flux:text size="sm">{{ __('Check-in window') }}</flux:text>
                <flux:text>
                    @if ($session !== null)
                        {{ $session->checkInOpensAt()->format('g:i A') }} – {{ $session->checkInClosesAt()->format('g:i A') }}
                    @else
                        {{ $event->checkInOpensAt()->format('g:i A') }} – {{ $event->checkInClosesAt()->format('g:i A') }}
                    @endif
                </flux:text>
            </div>
        </div>

        <div class="flex flex-wrap gap-2">
            <flux:button variant="primary" icon="calendar-days" :href="route('registrations.index')" wire:navigate>
                {{ __('View my registrations') }}
            </flux:button>

            <flux:button variant="ghost" :href="route('dashboard')" wire:navigate>
                {{ __('Dashboard') }}
            </flux:button>
        </div>
    </div>
</div>
