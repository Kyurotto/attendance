<?php

use App\Enums\RegistrationStatus;
use App\Models\AttendanceEntry;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\EventSession;
use App\Models\Registration;
use App\Support\SessionCheckIn;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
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
     * One of: success, timed_out, already, error.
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

            // A walk-in has no time in yet, so the scan must land in a time in
            // window or in the late time in allowance.
            if ($this->session === null
                && $event->openAttendanceWindow(type: 'in') === null
                && $this->lateTimeInWindow() === null) {
                $this->deny($this->eventWindowMessage('in'));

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
            // Second scan of the same session QR is the time out.
            if ($attendance->isCheckedOut()) {
                $this->already(__('You already timed out of :session at :time.', [
                    'session' => $this->session->title,
                    'time' => $attendance->checked_out_at?->format('g:i A'),
                ]));

                return;
            }

            $attendance->update([
                'checked_out_at' => now(),
                'checked_out_by' => Auth::user()->id,
            ]);

            $registration->forceFill([
                'checked_out_at' => $registration->checked_out_at ?? now(),
                'checked_out_by' => $registration->checked_out_by ?? Auth::user()->id,
            ])->save();

            AuditLog::record(
                'registration.checked_out',
                "{$registration->user->name} timed out of {$this->session->title} via the session QR code.",
                $registration,
                ['method' => 'qr', 'self' => true, 'session_id' => $this->session->id, 'session' => $this->session->title],
            );

            $this->timedOut(__('You timed out of :session at :time.', [
                'session' => $this->session->title,
                'time' => $attendance->checked_out_at->format('g:i A'),
            ]));

            return;
        }

        // Walk-ins skip the window: door staff register them on the spot.
        if (! $walkIn && ! $this->session->checkInIsOpen()) {
            $this->deny($this->closedMessage($this->session->checkInOpensAt(), $this->session->checkInClosesAt(), $this->session->title));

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

    /**
     * Each scan is a time in or a time out, and the clock decides which one.
     *
     * - No open entry and a time in window is open: record the time in.
     * - An open entry and a time out window is open: record the time out.
     * - Anything else is refused, so a scan cannot pass the window limits.
     */
    private function checkInToEvent(Registration $registration, bool $walkIn): void
    {
        $openEntry = $registration->attendanceEntries()
            ->where('event_id', $this->event->id)
            ->whereNull('timed_out_at')
            ->latest('timed_in_at')
            ->first();

        if ($openEntry !== null) {
            $window = $this->event->openAttendanceWindow(type: 'out');

            if ($window === null) {
                $this->deny($this->eventWindowMessage('out'));

                return;
            }

            $now = now();

            $openEntry->update([
                'timed_out_at' => $now,
                'timed_out_by' => Auth::id(),
            ]);

            $registration->forceFill([
                'checked_out_at' => $now,
                'checked_out_by' => Auth::id(),
            ])->save();

            AuditLog::record(
                'registration.checked_out',
                "{$registration->user->name} timed out of {$this->event->title} via the event QR code.",
                $registration,
                ['method' => 'qr', 'self' => true, 'period' => $window['period']],
            );

            $this->timedOut(__('You timed out at :time.', [
                'time' => $now->format('g:i A'),
            ]));

            return;
        }

        $window = $this->event->openAttendanceWindow(type: 'in');
        $isLate = false;
        $isFallback = false;

        if ($window === null) {
            // A student who misses the time in window may still time in while
            // the event is running, and the record is marked late.
            $legacyOpen = $registration->isCheckedIn()
                && ! $registration->isCheckedOut()
                && ! $registration->attendanceEntries()->exists();

            $window = $legacyOpen
                ? $this->event->openAttendanceWindow()
                : $this->lateTimeInWindow();

            // If late window points to a period that already has a completed
            // entry, don't use it — guide to the next time-in window instead.
            if ($window !== null && $window['type'] === 'in') {
                $completed = $registration->attendanceEntries()
                    ->where('event_id', $this->event->id)
                    ->where('period', $window['period'])
                    ->whereNotNull('timed_out_at')
                    ->exists();

                if ($completed) {
                    $window = null;
                }
            }

            $isLate = $window !== null && $window['type'] === 'in';

            // Fall back to an open time out window so the duplicate checks
            // below can still explain what happened.
            $window ??= $this->event->openAttendanceWindow();
            $isFallback = $window !== null && $window['type'] !== 'in';
        }

        if ($window === null) {
            $this->deny($this->eventWindowMessage('in'));

            return;
        }

        $existing = $registration->attendanceEntries()
            ->where('event_id', $this->event->id)
            ->where('period', $window['period'])
            ->first();

        // Only block on "already timed out" if we're actually trying to time IN
        // for this period (not a fallback to a time-out window for error messaging).
        if (! $isFallback && $existing?->isTimedOut()) {
            $this->already(__('You already timed in and out for the :period. Ask the officer if you need to fix this.', [
                'period' => $existing->periodLabel(),
            ]));

            return;
        }

        if ($window['type'] !== 'in') {
            // Older attendance has no morning/afternoon entry. Close it here so
            // a checked-in student can still time out.
            if ($registration->isCheckedIn() && ! $registration->isCheckedOut()) {
                $now = now();

                $registration->forceFill([
                    'checked_out_at' => $now,
                    'checked_out_by' => Auth::id(),
                ])->save();

                AuditLog::record(
                    'registration.checked_out',
                    "{$registration->user->name} timed out of {$this->event->title} via the event QR code.",
                    $registration,
                    ['method' => 'qr', 'self' => true, 'period' => $window['period']],
                );

                $this->timedOut(__('You timed out at :time.', [
                    'time' => $now->format('g:i A'),
                ]));

                return;
            }

            // The clock is inside a time out window.
            // If this period is already completed:
            // - If we're still in that period's time-out window → "Already timed out"
            // - If that time-out window has closed → guide to next time-in window
            if ($existing?->isTimedOut()) {
                $outWindow = $this->event->openAttendanceWindow(now(), 'out');
                if ($outWindow !== null && $outWindow['period'] === $window['period']) {
                    // Still in the time-out window for this period
                    $this->already(__('You already timed in and out for the :period. Ask the officer if you need to fix this.', [
                        'period' => $existing->periodLabel(),
                    ]));
                } else {
                    // Time-out window for this period has closed
                    $this->deny($this->eventWindowMessage('in'));
                }

                return;
            }

            // The clock is inside a time out window, but this student never timed in.
            $this->deny(__('Time out is open now. You have no time in for the :period. Ask the officer to check you in.', [
                'period' => $window['period'] === 'afternoon' ? __('afternoon') : __('morning'),
            ]));

            return;
        }

        $now = now();

        AttendanceEntry::query()->create([
            'event_id' => $this->event->id,
            'registration_id' => $registration->id,
            'period' => $window['period'],
            'timed_in_at' => $now,
            'timed_in_by' => Auth::id(),
            'method' => 'qr',
        ]);

        $registration->forceFill([
            'status' => RegistrationStatus::CheckedIn,
            'checked_in_at' => $registration->checked_in_at ?? $now,
            'checked_in_by' => $registration->checked_in_by ?? Auth::id(),
            'check_in_method' => 'qr',
            'checked_out_at' => null,
            'checked_out_by' => null,
            'notes' => $walkIn ? __('Self check-in (walk-in).') : $registration->notes,
        ])->save();

        if ($walkIn) {
            $this->recordWalkIn($registration);
        } else {
            AuditLog::record(
                'registration.checked_in',
                "{$registration->user->name} checked in to {$this->event->title} via the event QR code.",
                $registration,
                ['method' => 'qr', 'self' => true, 'period' => $window['period'], 'late' => $isLate],
            );
        }

        $this->confirm($isLate
            ? __('You timed in late for the :period at :time.', [
                'period' => $window['period'] === 'afternoon' ? __('afternoon') : __('morning'),
                'time' => $now->format('g:i A'),
            ])
            : __('You timed in for the :period at :time.', [
                'period' => $window['period'] === 'afternoon' ? __('afternoon') : __('morning'),
                'time' => $now->format('g:i A'),
            ]));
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

    /**
     * The time in window for the current half of the day once it has closed.
     *
     * @return array{period: string, type: string, label: string, opens: CarbonInterface, closes: CarbonInterface}|null
     */
    private function lateTimeInWindow(): ?array
    {
        if ($this->event->hasEnded()) {
            return null;
        }

        $now = now();
        $period = $now->hour < 12 ? 'morning' : 'afternoon';

        foreach ($this->event->attendanceWindows('in') as $window) {
            if ($window['period'] === $period && $now->greaterThan($window['closes'])) {
                return $window;
            }
        }

        return null;
    }

    /**
     * Tell the student when the door is actually open, so an early or late
     * scan does not stall the queue.
     */
    private function closedMessage(CarbonInterface $opensAt, CarbonInterface $closesAt, ?string $subject = null): string
    {
        $subject ??= $this->event->title;
        $format = 'M j, Y g:i A';

        return Carbon::now()->lessThan($opensAt)
            ? __('Check-in for :subject opens :time. Ask the officer to check you in.', [
                'subject' => $subject,
                'time' => $opensAt->format($format),
            ])
            : __('Check-in for :subject closed :time. Ask the officer to check you in.', [
                'subject' => $subject,
                'time' => $closesAt->format($format),
            ]);
    }

    /**
     * Tell the student when the next time in or time out window opens, or
     * when the last one closed.
     */
    private function eventWindowMessage(string $type): string
    {
        $label = $type === 'in' ? __('Time in') : __('Time out');
        $upcoming = $this->event->nextAttendanceWindow($type);

        if ($upcoming !== null) {
            return __(':label for :event opens :time. Ask the officer to check you in.', [
                'label' => $label,
                'event' => $this->event->title,
                'time' => $upcoming['opens']->format('M j, g:i A'),
            ]);
        }

        $windows = $this->event->attendanceWindows();
        $last = end($windows);

        if ($last === false) {
            return __('Attendance is closed. Ask the officer to check you in.');
        }

        return __('Attendance for :event closed :time. Ask the officer to check you in.', [
            'event' => $this->event->title,
            'time' => $last['closes']->format('M j, g:i A'),
        ]);
    }

    private function confirm(string $message): void
    {
        $this->status = 'success';
        $this->message = $message;
    }

    private function timedOut(string $message): void
    {
        $this->status = 'timed_out';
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
                <flux:callout.text>{{ __('Scan the event QR again inside a time out window to time out — no need to fall in line.') }}</flux:callout.text>
            </flux:callout>
        @elseif ($status === 'timed_out')
            <flux:callout variant="success" icon="arrow-right-start-on-rectangle">
                <flux:callout.heading>{{ __('Time out recorded') }}</flux:callout.heading>
                <flux:callout.text>{{ $message }}</flux:callout.text>
            </flux:callout>
        @elseif ($status === 'already')
            <flux:callout variant="warning" icon="information-circle">
                <flux:callout.heading>{{ __('Already timed out') }}</flux:callout.heading>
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
                @if ($session !== null)
                    <flux:text>
                        {{ $session->checkInOpensAt()->format('g:i A') }} – {{ $session->checkInClosesAt()->format('g:i A') }}
                    </flux:text>
                @else
                    <div class="space-y-1">
                        @foreach ($event->attendanceWindows() as $window)
                            <flux:text wire:key="window-{{ $window['period'] }}-{{ $window['type'] }}">
                                {{ $window['label'] }}: {{ $window['opens']->format('g:i A') }} – {{ $window['closes']->format('g:i A') }}
                            </flux:text>
                        @endforeach
                    </div>
                @endif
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
