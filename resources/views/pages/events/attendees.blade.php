<?php

use App\Enums\RegistrationStatus;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\EventSession;
use App\Models\Registration;
use App\Models\Student;
use App\Notifications\RegistrationConfirmed;
use App\Notifications\RegistrationRejected;
use App\Support\CheckInThrottle;
use App\Support\SessionCheckIn;
use App\Support\WaitlistPromoter;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Attendees')] class extends Component {
    #[Locked]
    public Event $event;

    public string $search = '';

    public string $statusFilter = '';

    public string $walkInStudentNo = '';

    public string $scanMessage = '';

    public string $scanVariant = 'success';

    public ?int $overrideId = null;

    public string $overrideName = '';

    public string $overrideReason = '';

    public ?int $sessionId = null;

    public ?int $overrideSessionId = null;

    public ?int $rejectId = null;

    public string $rejectName = '';

    public string $rejectReason = '';

    public function mount(Event $event): void
    {
        abort_unless($event->canManageAttendance(Auth::user()), 403);

        $this->event = $event;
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
        return $this->event->sessions()->withCount('attendance')->get();
    }

    /**
     * The IDs of the sessions an attendee must attend for a certificate.
     *
     * @return array<int, int>
     */
    #[Computed]
    public function requiredSessionIds(): array
    {
        return $this->sessions
            ->where('is_required', true)
            ->pluck('id')
            ->all();
    }

    /**
     * The session the scanner is currently writing attendance to.
     */
    #[Computed]
    public function selectedSession(): ?EventSession
    {
        if ($this->sessionId === null) {
            return null;
        }

        return $this->sessions->firstWhere('id', $this->sessionId);
    }

    /**
     * The signed link encoded in the QR code students scan to check themselves in.
     */
    #[Computed]
    public function checkInQrUrl(): string
    {
        $session = $this->selectedSession;

        $closesAt = $session?->checkInClosesAt() ?? $this->event->checkInClosesAt();

        $expires = ($closesAt->isFuture() ? $closesAt : now()->addHours(2))->copy()->addHour();

        $parameters = ['event' => $this->event->id];

        if ($session !== null) {
            $parameters['session'] = $session->id;
        }

        return URL::temporarySignedRoute('checkin.event', $expires, $parameters);
    }

    private function defaultSessionId(): ?int
    {
        $sessions = $this->event->sessions()->get();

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

    /**
     * The registrations shown in the attendee table.
     *
     * @return Collection<int, Registration>
     */
    #[Computed]
    public function registrations(): Collection
    {
        return $this->event->registrations()
            ->with(['user.student.department', 'checkedInBy', 'sessionAttendance'])
            ->when($this->search !== '', function ($query) {
                $term = '%'.$this->search.'%';

                $query->where(function ($query) use ($term) {
                    $query->whereHas('user', function ($query) use ($term) {
                        $query->where('name', 'like', $term)
                            ->orWhere('email', 'like', $term);
                    })->orWhereHas('user.student', fn ($query) => $query->where('student_no', 'like', $term));
                });
            })
            ->when($this->statusFilter !== '', fn ($query) => $query->where('status', $this->statusFilter))
            ->orderBy('id')
            ->get();
    }

    /**
     * @return array{active: int, checked_in: int, waitlisted: int, pending: int, cancelled: int}
     */
    #[Computed]
    public function counts(): array
    {
        $registrations = $this->event->registrations();

        return [
            'active' => (clone $registrations)->active()->count(),
            'checked_in' => (clone $registrations)->checkedIn()->count(),
            'waitlisted' => (clone $registrations)->waitlisted()->count(),
            'pending' => (clone $registrations)->pending()->count(),
            'cancelled' => (clone $registrations)->where('status', RegistrationStatus::Cancelled->value)->count(),
        ];
    }

    public function checkInByToken(string $decoded): void
    {
        abort_unless($this->event->canManageAttendance(Auth::user()), 403);

        if (! CheckInThrottle::scan(Auth::user())) {
            $this->scanResult(__('Too many scans in a short time. Wait a minute and try again.'), 'danger');

            return;
        }

        $registration = $this->event->registrations()
            ->with(['user.student'])
            ->where('qr_token', $this->extractToken($decoded))
            ->first();

        if ($registration === null) {
            $this->scanResult(__('This ticket does not belong to this event.'), 'danger');

            return;
        }

        $name = $registration->user->name;
        $session = $this->selectedSession();

        if ($this->event->hasSessions() && $session === null) {
            $this->scanResult(__('Choose a session before scanning.'), 'danger');

            return;
        }

        if (! $registration->isActive()) {
            $this->scanResult(__(':name has an inactive registration (:status).', [
                'name' => $name,
                'status' => $registration->status->label(),
            ]), 'danger');

            return;
        }

        if ($session !== null) {
            $this->scanIntoSession($session, $registration, $name);

            return;
        }

        if ($registration->isCheckedIn()) {
            $this->scanResult(
                __(':name was already checked in at :time.', [
                    'name' => $name,
                    'time' => $registration->checked_in_at?->format('g:i A'),
                ]),
                'warning',
            );

            return;
        }

        if (! $this->event->checkInIsOpen()) {
            $this->scanResult(
                __('Check-in is closed right now. Use manual check-in from the attendee list to override.'),
                'danger',
            );

            return;
        }

        $registration->checkIn(Auth::user(), 'qr');

        AuditLog::record(
            'registration.checked_in',
            "{$name} checked in to {$this->event->title} via QR.",
            $registration,
            ['method' => 'qr'],
        );

        unset($this->registrations, $this->counts, $this->sessions, $this->requiredSessionIds);

        $this->scanResult(__(':name is checked in.', ['name' => $name]), 'success');
    }

    private function scanIntoSession(EventSession $session, Registration $registration, string $name): void
    {
        $attendance = $registration->sessionAttendance()
            ->where('event_session_id', $session->id)
            ->first();

        if ($attendance !== null) {
            $this->scanResult(__(':name was already checked in to :session at :time.', [
                'name' => $name,
                'session' => $session->title,
                'time' => $attendance->checked_in_at?->format('g:i A'),
            ]), 'warning');

            return;
        }

        if (! $session->checkInIsOpen()) {
            $this->scanResult(__('Check-in is closed for :session. Use manual check-in with a reason.', [
                'session' => $session->title,
            ]), 'danger');

            return;
        }

        app(SessionCheckIn::class)->record($session, $registration, Auth::user(), 'qr');

        unset($this->registrations, $this->counts, $this->sessions, $this->requiredSessionIds);

        $this->scanResult(__(':name is checked in to :session.', [
            'name' => $name,
            'session' => $session->title,
        ]), 'success');
    }

    public function manualCheckIn(int $registrationId): void
    {
        abort_unless($this->event->canManageAttendance(Auth::user()), 403);

        if (! CheckInThrottle::manual(Auth::user())) {
            Flux::toast(variant: 'danger', text: __('Too many check-in attempts. Wait a minute and try again.'));

            return;
        }

        $registration = $this->findRegistration($registrationId);

        if (! $registration->isActive()) {
            Flux::toast(variant: 'danger', text: __('Only active registrations can be checked in.'));

            return;
        }

        $session = $this->selectedSession();

        if ($this->event->hasSessions() && $session === null) {
            Flux::toast(variant: 'danger', text: __('Choose a session before checking anyone in.'));

            return;
        }

        if ($session !== null) {
            if ($this->alreadyAttended($registration, $session)) {
                Flux::toast(variant: 'warning', text: __(':name is already checked in to :session.', [
                    'name' => $registration->user->name,
                    'session' => $session->title,
                ]));

                return;
            }

            if (! $session->checkInIsOpen()) {
                $this->openOverride($registrationId, $session->id);

                return;
            }

            $this->recordSessionCheckIn($registration, $session, __('Manual check-in.'));

            return;
        }

        if ($registration->isCheckedIn()) {
            Flux::toast(variant: 'warning', text: __(':name is already checked in.', ['name' => $registration->user->name]));

            return;
        }

        if (! $this->event->checkInIsOpen()) {
            $this->openOverride($registrationId);

            return;
        }

        $this->recordManualCheckIn($registration, 'manual');
    }

    public function openOverride(int $registrationId, ?int $sessionId = null): void
    {
        abort_unless($this->event->canManageAttendance(Auth::user()), 403);

        $registration = $this->findRegistration($registrationId);

        $this->resetValidation();
        $this->overrideId = $registration->id;
        $this->overrideSessionId = $sessionId;
        $this->overrideName = $registration->user->name;
        $this->overrideReason = '';

        Flux::modal('manual-check-in')->show();
    }

    public function confirmOverride(): void
    {
        abort_unless($this->event->canManageAttendance(Auth::user()), 403);

        if ($this->overrideId === null) {
            return;
        }

        $validated = $this->validate([
            'overrideReason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        if (! CheckInThrottle::manual(Auth::user())) {
            Flux::toast(variant: 'danger', text: __('Too many check-in attempts. Wait a minute and try again.'));

            return;
        }

        $registration = $this->findRegistration($this->overrideId);

        if (! $registration->isActive()) {
            $this->closeOverride();
            Flux::toast(variant: 'danger', text: __('Only active registrations can be checked in.'));

            return;
        }

        if ($this->overrideSessionId !== null) {
            $session = $this->event->sessions()->find($this->overrideSessionId);

            if ($session === null) {
                $this->closeOverride();
                Flux::toast(variant: 'danger', text: __('That session no longer exists.'));

                return;
            }

            if ($this->alreadyAttended($registration, $session)) {
                $this->closeOverride();
                Flux::toast(variant: 'warning', text: __(':name is already checked in to :session.', [
                    'name' => $registration->user->name,
                    'session' => $session->title,
                ]));

                return;
            }

            $this->recordSessionCheckIn($registration, $session, $validated['overrideReason']);

            $this->closeOverride();

            return;
        }

        if ($registration->isCheckedIn()) {
            $this->closeOverride();
            Flux::toast(variant: 'warning', text: __(':name is already checked in.', ['name' => $registration->user->name]));

            return;
        }

        $this->recordManualCheckIn($registration, $validated['overrideReason']);

        $this->closeOverride();
    }

    private function closeOverride(): void
    {
        $this->overrideId = null;
        $this->overrideSessionId = null;
        $this->overrideName = '';
        $this->overrideReason = '';

        Flux::modal('manual-check-in')->close();
    }

    private function alreadyAttended(Registration $registration, EventSession $session): bool
    {
        return $registration->sessionAttendance()
            ->where('event_session_id', $session->id)
            ->exists();
    }

    private function recordSessionCheckIn(Registration $registration, EventSession $session, ?string $notes = null): void
    {
        app(SessionCheckIn::class)->record($session, $registration, Auth::user(), 'manual', $notes);

        unset($this->registrations, $this->counts, $this->sessions, $this->requiredSessionIds);

        Flux::toast(variant: 'success', text: __(':name is checked in to :session.', [
            'name' => $registration->user->name,
            'session' => $session->title,
        ]));
    }

    public function promote(int $registrationId): void
    {
        abort_unless($this->event->canManageAttendance(Auth::user()), 403);

        $registration = $this->findRegistration($registrationId);

        if (! $registration->isWaitlisted()) {
            Flux::toast(variant: 'danger', text: __('This attendee is not on the waitlist.'));

            return;
        }

        if (! $this->event->hasCapacity()) {
            Flux::toast(variant: 'danger', text: __('This event is at capacity. Raise the participant limit first.'));

            return;
        }

        $promoted = app(WaitlistPromoter::class)->promote($registration);

        unset($this->registrations, $this->counts, $this->sessions, $this->requiredSessionIds);

        if (! $promoted) {
            Flux::toast(variant: 'danger', text: __(':name could not be promoted. The event may have filled up.', [
                'name' => $registration->user->name,
            ]));

            return;
        }

        Flux::toast(variant: 'success', text: __(':name has been promoted from the waitlist.', [
            'name' => $registration->user->name,
        ]));
    }

    public function approve(int $registrationId): void
    {
        abort_unless($this->event->canManageAttendance(Auth::user()), 403);

        $registration = $this->findRegistration($registrationId);

        if (! $registration->isPending()) {
            Flux::toast(variant: 'warning', text: __('This signup is no longer pending.'));

            return;
        }

        $status = DB::transaction(function () use ($registration): RegistrationStatus {
            $event = Event::query()->lockForUpdate()->findOrFail($this->event->id);

            $registration->refresh();

            if (! $registration->isPending()) {
                return $registration->status;
            }

            $status = $event->hasCapacity()
                ? RegistrationStatus::Registered
                : RegistrationStatus::Waitlisted;

            $registration->forceFill([
                'status' => $status,
                'registered_at' => now(),
            ])->save();

            return $status;
        });

        if (! in_array($status, [RegistrationStatus::Registered, RegistrationStatus::Waitlisted], true)) {
            unset($this->registrations, $this->counts, $this->sessions, $this->requiredSessionIds);

            Flux::toast(variant: 'warning', text: __('This signup is no longer pending.'));

            return;
        }

        AuditLog::record(
            'registration.approved',
            "{$registration->user->name}'s signup for {$this->event->title} was approved.",
            $registration,
            ['status' => $status->value],
        );

        $registration->user->notify(new RegistrationConfirmed($registration));

        unset($this->registrations, $this->counts, $this->sessions, $this->requiredSessionIds);

        Flux::toast(
            variant: $status === RegistrationStatus::Waitlisted ? 'warning' : 'success',
            text: $status === RegistrationStatus::Waitlisted
                ? __(':name is approved and added to the waitlist.', ['name' => $registration->user->name])
                : __(':name is approved and registered.', ['name' => $registration->user->name]),
        );
    }

    public function openReject(int $registrationId): void
    {
        abort_unless($this->event->canManageAttendance(Auth::user()), 403);

        $registration = $this->findRegistration($registrationId);

        if (! $registration->isPending()) {
            Flux::toast(variant: 'warning', text: __('This signup is no longer pending.'));

            return;
        }

        $this->resetValidation();
        $this->rejectId = $registration->id;
        $this->rejectName = $registration->user->name;
        $this->rejectReason = '';

        Flux::modal('reject-signup')->show();
    }

    public function confirmReject(): void
    {
        abort_unless($this->event->canManageAttendance(Auth::user()), 403);

        if ($this->rejectId === null) {
            return;
        }

        $validated = $this->validate([
            'rejectReason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $registration = $this->findRegistration($this->rejectId);

        if (! $registration->isPending()) {
            $this->closeReject();

            Flux::toast(variant: 'warning', text: __('This signup is no longer pending.'));

            return;
        }

        $registration->forceFill([
            'status' => RegistrationStatus::Rejected,
            'notes' => $validated['rejectReason'],
        ])->save();

        AuditLog::record(
            'registration.rejected',
            "{$registration->user->name}'s signup for {$this->event->title} was rejected.",
            $registration,
            ['reason' => $validated['rejectReason']],
        );

        $registration->user->notify(new RegistrationRejected($registration, $validated['rejectReason']));

        $this->closeReject();

        unset($this->registrations, $this->counts, $this->sessions, $this->requiredSessionIds);

        Flux::toast(variant: 'success', text: __(':name has been notified that their signup was not approved.', [
            'name' => $registration->user->name,
        ]));
    }

    private function closeReject(): void
    {
        $this->rejectId = null;
        $this->rejectName = '';
        $this->rejectReason = '';

        Flux::modal('reject-signup')->close();
    }

    public function addWalkIn(): void
    {
        abort_unless($this->event->canManageAttendance(Auth::user()), 403);

        if (! CheckInThrottle::manual(Auth::user())) {
            Flux::toast(variant: 'danger', text: __('Too many check-in attempts. Wait a minute and try again.'));

            return;
        }

        $validated = $this->validate([
            'walkInStudentNo' => ['required', 'string', 'max:30'],
        ]);

        $student = Student::query()
            ->with('user')
            ->where('student_no', $validated['walkInStudentNo'])
            ->first();

        if ($student === null || ! $student->user->is_active) {
            Flux::toast(variant: 'danger', text: __('No active student found with that student number.'));

            return;
        }

        $name = $student->user->name;

        $session = $this->selectedSession();

        if ($this->event->hasSessions() && $session === null) {
            Flux::toast(variant: 'danger', text: __('Choose a session before checking anyone in.'));

            return;
        }

        $registration = $this->event->registrations()
            ->where('user_id', $student->user_id)
            ->first();

        if ($registration !== null) {
            $alreadyIn = $session !== null
                ? $this->alreadyAttended($registration, $session)
                : $registration->isCheckedIn();

            if ($alreadyIn) {
                Flux::toast(variant: 'warning', text: $session !== null
                    ? __(':name is already checked in to :session.', ['name' => $name, 'session' => $session->title])
                    : __(':name is already checked in.', ['name' => $name]));

                return;
            }
        }

        $occupiesSlot = $registration !== null && $registration->isActive();

        if (! $occupiesSlot && ! $this->event->hasCapacity()) {
            Flux::toast(variant: 'danger', text: __('This event is at capacity. Raise the participant limit first.'));

            return;
        }

        if ($registration === null) {
            $registration = $this->event->registrations()->create([
                'user_id' => $student->user_id,
                'status' => RegistrationStatus::Registered,
                'registered_at' => now(),
            ]);
        } elseif (! $registration->isActive()) {
            $registration->update(['status' => RegistrationStatus::Registered]);
        }

        // Walk-ins skip the check-in window: door staff register them on the spot.
        if ($session !== null) {
            app(SessionCheckIn::class)->record($session, $registration, Auth::user(), 'manual', __('Walk-in at the door.'));
        } else {
            $registration->checkIn(Auth::user(), 'manual', __('Walk-in at the door.'));
        }

        AuditLog::record(
            'registration.walk_in',
            "{$name} was checked in as a walk-in for {$this->event->title}.",
            $registration,
            [
                'student_no' => $student->student_no,
                'session_id' => $session?->id,
                'session' => $session?->title,
            ],
        );

        unset($this->registrations, $this->counts, $this->sessions, $this->requiredSessionIds);

        $this->walkInStudentNo = '';

        Flux::toast(variant: 'success', text: $session !== null
            ? __(':name checked in as a walk-in to :session.', ['name' => $name, 'session' => $session->title])
            : __(':name checked in as a walk-in.', ['name' => $name]));
    }

    private function recordManualCheckIn(Registration $registration, string $reason): void
    {
        $registration->checkIn(Auth::user(), 'manual', $reason);

        AuditLog::record(
            'registration.checked_in',
            "{$registration->user->name} was manually checked in to {$this->event->title}.",
            $registration,
            ['method' => 'manual', 'reason' => $reason],
        );

        unset($this->registrations, $this->counts, $this->sessions, $this->requiredSessionIds);

        Flux::toast(variant: 'success', text: __(':name is checked in.', ['name' => $registration->user->name]));
    }

    private function findRegistration(int $registrationId): Registration
    {
        return $this->event->registrations()
            ->with(['user.student'])
            ->findOrFail($registrationId);
    }

    private function extractToken(string $decoded): string
    {
        $decoded = trim($decoded);

        if (str_contains($decoded, '/')) {
            $path = parse_url($decoded, PHP_URL_PATH);

            if (is_string($path) && $path !== '') {
                $decoded = basename($path);
            }
        }

        return $decoded;
    }

    private function scanResult(string $message, string $variant): void
    {
        $this->scanMessage = $message;
        $this->scanVariant = $variant;
    }
}; ?>

<div class="flex w-full flex-1 flex-col gap-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div class="space-y-1">
            <flux:button size="sm" variant="ghost" icon="arrow-left" :href="route('events.show', $event)" wire:navigate>
                {{ __('Event details') }}
            </flux:button>

            <flux:heading level="1">{{ __('Attendees') }}</flux:heading>
            <flux:subheading>{{ $event->title }} · {{ $event->starts_at->format('M j, Y g:i A') }}</flux:subheading>
        </div>

        <div class="flex flex-wrap gap-2">
            @if ($this->sessions->isNotEmpty())
                <flux:button variant="ghost" icon="calendar-days" :href="route('events.sessions', $event)" wire:navigate>
                    {{ __('Sessions') }}
                </flux:button>
            @endif

            <flux:button variant="ghost" icon="chart-bar" :href="route('events.insights', $event)" wire:navigate>
                {{ __('Insights') }}
            </flux:button>

            <flux:button variant="ghost" icon="arrow-down-tray" :href="route('events.attendance.report', $event)">
                {{ __('Export CSV') }}
            </flux:button>

            <flux:modal.trigger name="scan-attendee">
                <flux:button variant="primary" icon="qr-code">{{ __('Scan QR') }}</flux:button>
            </flux:modal.trigger>
        </div>
    </div>

    @if ($this->sessions->isNotEmpty())
        <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <div class="flex flex-wrap items-end gap-4">
                <flux:select wire:model.live="sessionId" :label="__('Checking in to')" class="w-full sm:w-80">
                    @foreach ($this->sessions as $session)
                        <flux:select.option :value="$session->id">
                            {{ $session->title }} · {{ $session->starts_at->format('M j, g:i A') }}
                            {{ $session->is_required ? __('(required)') : __('(optional)') }}
                        </flux:select.option>
                    @endforeach
                </flux:select>

                @if ($this->selectedSession !== null)
                    <div class="space-y-1">
                        <flux:text size="sm" class="font-medium">
                            {{ __('Check-in window') }}
                            @if ($this->selectedSession->checkInIsOpen())
                                <flux:badge color="green" size="sm">{{ __('Open now') }}</flux:badge>
                            @endif
                        </flux:text>

                        <flux:text size="sm">
                            {{ $this->selectedSession->checkInOpensAt()->format('M j, g:i A') }}
                            – {{ $this->selectedSession->checkInClosesAt()->format('M j, g:i A') }}
                            · {{ $this->selectedSession->effectiveVenue() }}
                        </flux:text>

                        <flux:text size="sm" class="text-zinc-500">
                            {{ __(':attended of :total attendees checked in', [
                                'attended' => $this->selectedSession->attendance_count,
                                'total' => $this->counts['active'],
                            ]) }}
                        </flux:text>
                    </div>
                @endif
            </div>
        </div>
    @endif

    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
        <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:text size="sm">{{ __('Registered') }}</flux:text>
            <div class="mt-1 text-2xl font-semibold">{{ $this->counts['active'] }}</div>
        </div>

        <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:text size="sm">{{ __('Checked in') }}</flux:text>
            <div class="mt-1 text-2xl font-semibold">{{ $this->counts['checked_in'] }}</div>
        </div>

        <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:text size="sm">{{ __('Waitlisted') }}</flux:text>
            <div class="mt-1 text-2xl font-semibold">{{ $this->counts['waitlisted'] }}</div>
        </div>

        <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:text size="sm">{{ __('Pending') }}</flux:text>
            <div class="mt-1 text-2xl font-semibold">{{ $this->counts['pending'] }}</div>
        </div>

        <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:text size="sm">{{ __('Capacity') }}</flux:text>
            <div class="mt-1 text-2xl font-semibold">
                {{ $event->max_participants !== null ? $event->max_participants : '∞' }}
            </div>
        </div>
    </div>

    @if ($this->sessions->isEmpty() && ! $event->checkInIsOpen())
        <flux:callout variant="warning" icon="clock">
            <flux:callout.text>
                {{ __('Check-in is closed. QR scans are rejected; use the attendee list to check someone in with a reason.') }}
                {{ __('Window: :from – :to', [
                    'from' => $event->checkInOpensAt()->format('M j, g:i A'),
                    'to' => $event->checkInClosesAt()->format('M j, g:i A'),
                ]) }}
            </flux:callout.text>
        </flux:callout>
    @elseif ($this->selectedSession !== null && ! $this->selectedSession->checkInIsOpen())
        <flux:callout variant="warning" icon="clock">
            <flux:callout.text>
                {{ __('Check-in is closed for :session. QR scans are rejected; use the attendee list to check someone in with a reason.', [
                    'session' => $this->selectedSession->title,
                ]) }}
            </flux:callout.text>
        </flux:callout>
    @endif

    @if ($scanMessage !== '')
        <flux:callout :variant="$scanVariant">
            <flux:callout.text>{{ $scanMessage }}</flux:callout.text>
        </flux:callout>
    @endif

    <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
        <section class="space-y-4">
            <div class="flex flex-wrap items-center gap-3">
                <flux:input
                    wire:model.live.debounce.400ms="search"
                    icon="magnifying-glass"
                    :placeholder="__('Search name or student number')"
                    class="w-full sm:w-72"
                />

                <flux:select wire:model.live="statusFilter" class="w-full sm:w-48">
                    <flux:select.option value="">{{ __('All statuses') }}</flux:select.option>
                    @foreach (RegistrationStatus::options() as $value => $label)
                        <flux:select.option :value="$value">{{ $label }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('Attendee') }}</flux:table.column>
                    <flux:table.column>{{ __('Status') }}</flux:table.column>
                    @if ($this->sessions->isNotEmpty())
                        <flux:table.column>{{ __('Sessions') }}</flux:table.column>
                    @endif
                    <flux:table.column>{{ __('Checked in') }}</flux:table.column>
                    <flux:table.column />
                </flux:table.columns>

                <flux:table.rows>
                    @forelse ($this->registrations as $registration)
                        @php
                            $attendedIds = $registration->sessionAttendance->pluck('event_session_id')->all();
                            $requiredIds = $this->requiredSessionIds;
                            $completedSessions = $requiredIds === []
                                ? $registration->isCheckedIn()
                                : array_diff($requiredIds, $attendedIds) === [];
                            $sessionOpen = $this->selectedSession !== null && $this->selectedSession->checkInIsOpen();
                            $attendedSelected = $this->selectedSession !== null && in_array($this->selectedSession->id, $attendedIds, true);
                        @endphp

                        <flux:table.row :key="$registration->id">
                            <flux:table.cell>
                                <div class="grid">
                                    <span class="font-medium">{{ $registration->user->name }}</span>

                                    <flux:text size="sm">
                                        @if ($registration->user->student)
                                            {{ $registration->user->student->student_no }}
                                            @if ($registration->user->student->department)
                                                · {{ $registration->user->student->department->code }}
                                            @endif
                                        @else
                                            {{ $registration->user->email }}
                                        @endif
                                    </flux:text>
                                </div>
                            </flux:table.cell>

                            <flux:table.cell>
                                <flux:badge :color="$registration->status->color()" size="sm">
                                    {{ $registration->status->label() }}
                                </flux:badge>
                            </flux:table.cell>

                            @if ($this->sessions->isNotEmpty())
                                <flux:table.cell>
                                    @if ($requiredIds === [])
                                        <flux:text size="sm">
                                            {{ __(':count attended', ['count' => count($attendedIds)]) }}
                                        </flux:text>
                                    @else
                                        <div class="grid gap-1">
                                            <span class="text-sm">
                                                {{ __(':done of :required required', [
                                                    'done' => count(array_intersect($requiredIds, $attendedIds)),
                                                    'required' => count($requiredIds),
                                                ]) }}
                                            </span>

                                            @if ($completedSessions)
                                                <flux:badge color="green" size="sm">{{ __('Certificate ready') }}</flux:badge>
                                            @endif
                                        </div>
                                    @endif
                                </flux:table.cell>
                            @endif

                            <flux:table.cell>
                                @if ($registration->checked_in_at)
                                    <div class="grid">
                                        <span>{{ $registration->checked_in_at->format('M j, g:i A') }}</span>
                                        <flux:text size="sm">{{ $registration->checkedInBy?->name ?? '—' }}</flux:text>
                                    </div>
                                @else
                                    <flux:text size="sm">—</flux:text>
                                @endif
                            </flux:table.cell>

                            <flux:table.cell class="text-end">
                                @if ($registration->isPending())
                                    <div class="flex justify-end gap-2">
                                        <flux:button size="sm" variant="primary" wire:click="approve({{ $registration->id }})">
                                            {{ __('Approve') }}
                                        </flux:button>

                                        <flux:button size="sm" variant="ghost" wire:click="openReject({{ $registration->id }})">
                                            {{ __('Reject') }}
                                        </flux:button>
                                    </div>
                                @elseif ($registration->isWaitlisted())
                                    <flux:button size="sm" variant="primary" wire:click="promote({{ $registration->id }})">
                                        {{ __('Promote') }}
                                    </flux:button>
                                @elseif ($this->sessions->isNotEmpty() && $this->selectedSession !== null && ! $attendedSelected)
                                    <flux:button
                                        size="sm"
                                        :variant="$sessionOpen ? 'primary' : 'ghost'"
                                        wire:click="manualCheckIn({{ $registration->id }})"
                                    >
                                        {{ $sessionOpen ? __('Check in') : __('Check in (override)') }}
                                    </flux:button>
                                @elseif ($completedSessions && $event->hasEnded())
                                    <flux:button size="sm" variant="ghost" icon="arrow-down-tray" :href="route('certificates.download', $registration)">
                                        {{ __('Certificate') }}
                                    </flux:button>
                                @elseif ($registration->status === RegistrationStatus::Registered)
                                    <flux:button size="sm" wire:click="manualCheckIn({{ $registration->id }})">
                                        {{ __('Check in') }}
                                    </flux:button>
                                @endif
                            </flux:table.cell>
                        </flux:table.row>
                    @empty
                        <flux:table.row>
                            <flux:table.cell colspan="{{ $this->sessions->isNotEmpty() ? 5 : 4 }}">
                                <flux:text>{{ __('No attendees match this view yet.') }}</flux:text>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforelse
                </flux:table.rows>
            </flux:table>
        </section>

        <aside class="space-y-4">
            <div class="space-y-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                <flux:heading level="2" size="sm">{{ __('Walk-in check-in') }}</flux:heading>

                <flux:text size="sm">
                    @if ($this->selectedSession !== null)
                        {{ __('Add a student who did not register ahead of time. They are checked in to :session immediately.', ['session' => $this->selectedSession->title]) }}
                    @else
                        {{ __('Add a student who did not register ahead of time. They are checked in immediately.') }}
                    @endif
                </flux:text>

                <form wire:submit="addWalkIn" class="space-y-3">
                    <flux:input
                        wire:model="walkInStudentNo"
                        :label="__('Student number')"
                        placeholder="2026-00001"
                        required
                    />

                    <flux:button type="submit" variant="primary" class="w-full" icon="user-plus">
                        {{ __('Check in walk-in') }}
                    </flux:button>
                </form>
            </div>

            <div class="space-y-2 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                <flux:heading level="2" size="sm">{{ __('Check-in window') }}</flux:heading>

                @if ($this->selectedSession !== null)
                    <flux:text size="sm" class="font-medium">{{ $this->selectedSession->title }}</flux:text>
                    <flux:text size="sm">
                        {{ $this->selectedSession->checkInOpensAt()->format('M j, g:i A') }} – {{ $this->selectedSession->checkInClosesAt()->format('M j, g:i A') }}
                    </flux:text>
                @else
                    <flux:text size="sm">
                        {{ $event->checkInOpensAt()->format('M j, g:i A') }} – {{ $event->checkInClosesAt()->format('M j, g:i A') }}
                    </flux:text>
                @endif

                <flux:text size="sm">
                    {{ __('The QR scanner accepts one check-in per ticket and reports duplicates.') }}
                </flux:text>
            </div>
        </aside>
    </div>

    <flux:modal name="scan-attendee" class="md:w-[30rem]">
        <div class="space-y-4">
            <div>
                <flux:heading size="lg">{{ __('Event attendance') }}</flux:heading>
                <flux:subheading>
                    @if ($this->selectedSession !== null)
                        {{ __('Students scan the QR code below to check in to :session. You can also scan attendee tickets.', ['session' => $this->selectedSession->title]) }}
                    @else
                        {{ __('Students scan the QR code below to check in. You can also scan attendee tickets.') }}
                    @endif
                </flux:subheading>
            </div>

            <div class="space-y-2 rounded-lg border border-zinc-200 p-4 text-center dark:border-zinc-700">
                <div class="mx-auto w-fit rounded-md bg-white p-2">
                    {!! \App\Support\QrCode::svg($this->checkInQrUrl, 240, 1) !!}
                </div>

                <flux:text size="sm">{{ __('Scan this code with a student account to record attendance automatically.') }}</flux:text>

                <flux:text size="sm" class="break-all text-zinc-500">{{ $this->checkInQrUrl }}</flux:text>
            </div>

            <div class="flex items-center gap-3">
                <div class="h-px flex-1 bg-zinc-200 dark:bg-zinc-700"></div>
                <flux:text size="sm" class="text-zinc-500">{{ __('or scan the attendee ticket') }}</flux:text>
                <div class="h-px flex-1 bg-zinc-200 dark:bg-zinc-700"></div>
            </div>

            <div
                x-data="eventScanner({ onScan: (text) => $wire.checkInByToken(text) })"
                x-on:modal-show.document="if ($event.detail?.name === 'scan-attendee') preload()"
                x-on:modal-close.document="if (! $event.detail?.name || $event.detail.name === 'scan-attendee') stop()"
                class="space-y-3"
            >
                <div class="relative overflow-hidden rounded-lg" x-bind:class="starting && 'min-h-48'">
                    <div id="qr-reader" wire:ignore class="[&_video]:w-full"></div>

                    <div
                        x-cloak
                        x-show="starting"
                        class="absolute inset-0 z-10 flex items-center justify-center gap-2 border border-zinc-200 bg-zinc-50/95 text-sm text-zinc-600 dark:border-zinc-700 dark:bg-zinc-900/95 dark:text-zinc-300"
                    >
                        <flux:icon.loading variant="mini" />
                        <span>{{ __('Starting camera...') }}</span>
                    </div>
                </div>

                <flux:text x-cloak x-show="error" x-text="error" class="text-red-600 dark:text-red-400"></flux:text>

                <div class="flex justify-end gap-2">
                    <flux:button type="button" x-on:click="start()" x-bind:disabled="running || starting" variant="primary" icon="camera">
                        <span x-show="! starting">{{ __('Start camera') }}</span>
                        <span x-cloak x-show="starting">{{ __('Starting camera...') }}</span>
                    </flux:button>

                    <flux:button type="button" x-on:click="stop()" x-bind:disabled="! running && ! starting">
                        {{ __('Stop') }}
                    </flux:button>
                </div>
            </div>

            <flux:callout variant="secondary" icon="information-circle">
                <flux:callout.text>
                    {{ __('Camera access requires HTTPS or localhost. If the camera is unavailable, search for the attendee below and use the check-in button.') }}
                </flux:callout.text>
            </flux:callout>
        </div>
    </flux:modal>

    <flux:modal name="manual-check-in" class="md:w-96">
        <form wire:submit="confirmOverride" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Override check-in') }}</flux:heading>
                <flux:subheading>
                    @if ($this->overrideSessionId !== null)
                        {{ __('Check-in is closed. Provide a reason for checking in :name to this session.', ['name' => $overrideName]) }}
                    @else
                        {{ __('Check-in is closed. Provide a reason for checking in :name.', ['name' => $overrideName]) }}
                    @endif
                </flux:subheading>
            </div>

            <flux:textarea wire:model="overrideReason" :label="__('Reason')" rows="3" required />

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button variant="primary" type="submit">{{ __('Check in') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="reject-signup" class="md:w-96">
        <form wire:submit="confirmReject" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Reject signup') }}</flux:heading>
                <flux:subheading>
                    {{ __('Tell :name why their signup for this event was not approved. The reason is emailed to them.', ['name' => $rejectName]) }}
                </flux:subheading>
            </div>

            <flux:textarea wire:model="rejectReason" :label="__('Reason')" rows="3" required />

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button variant="danger" type="submit">{{ __('Reject signup') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
