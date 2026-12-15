<?php

use App\Enums\RegistrationStatus;
use App\Models\AttendanceEntry;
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
use Illuminate\Support\Carbon;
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

    #[Url(as: 'q')]
    public string $search = '';

    #[Url(as: 'status')]
    public string $statusFilter = '';

    #[Url(as: 'attendance')]
    public string $attendanceFilter = '';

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

        $windows = $this->event->attendanceWindows();
        $closesAt = $session?->checkInClosesAt() ?? (end($windows)['closes'] ?? $this->event->checkInClosesAt());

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
            ->with(['user.student.department', 'checkedInBy', 'checkedOutBy', 'attendanceEntries', 'sessionAttendance.checkedInBy', 'sessionAttendance.checkedOutBy'])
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
            ->when($this->attendanceFilter !== '', function ($query): void {
                $sessionId = $this->selectedSession()?->id;

                if ($sessionId) {
                    match ($this->attendanceFilter) {
                        'timed_in' => $query->whereHas('sessionAttendance', fn ($q) => $q->where('event_session_id', $sessionId)->whereNull('checked_out_at')),
                        'timed_out' => $query->whereHas('sessionAttendance', fn ($q) => $q->where('event_session_id', $sessionId)->whereNotNull('checked_out_at')),
                        'not_timed_in' => $query->whereDoesntHave('sessionAttendance', fn ($q) => $q->where('event_session_id', $sessionId)),
                        default => null,
                    };

                    return;
                }

                match ($this->attendanceFilter) {
                    'timed_in' => $query->whereNotNull('checked_in_at')->whereNull('checked_out_at'),
                    'timed_out' => $query->whereNotNull('checked_out_at'),
                    'not_timed_in' => $query->whereNull('checked_in_at'),
                    default => null,
                };
            })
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

    public function pendingTimeOutCount(): int
    {
        $session = $this->selectedSession();

        if ($this->event->hasSessions()) {
            if ($session === null) {
                return 0;
            }

            return $this->event->registrations()
                ->whereIn('status', [RegistrationStatus::Registered, RegistrationStatus::CheckedIn])
                ->whereHas('sessionAttendance', fn ($query) => $query->where('event_session_id', $session->id)->whereNull('checked_out_at'))
                ->count();
        }

        return $this->event->registrations()
            ->where(function ($query): void {
                $query->whereHas('attendanceEntries', fn ($query) => $query->whereNull('timed_out_at'))
                    ->orWhere(fn ($query) => $query->whereNotNull('checked_in_at')->whereNull('checked_out_at'));
            })
            ->count();
    }

    public function updatedSearch(): void
    {
        unset($this->registrations);
    }

    public function updatedStatusFilter(): void
    {
        unset($this->registrations);
    }

    public function updatedAttendanceFilter(): void
    {
        unset($this->registrations);
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->statusFilter = '';
        $this->attendanceFilter = '';
        unset($this->registrations);
    }

    public function checkInByToken(string $decoded): void
    {
        abort_unless($this->event->canManageAttendance(Auth::user()), 403);

        if (! CheckInThrottle::scan(Auth::user())) {
            $this->scanResult(__('Too many scans in a short time. Wait a minute and try again.'), 'danger');

            return;
        }

        $identifier = $this->extractToken($decoded);
        $session = $this->selectedSession();

        if ($this->event->hasSessions() && $session === null) {
            $this->scanResult(__('Choose a session before scanning.'), 'danger');

            return;
        }

        $result = app(\App\Support\AttendanceScanner::class)->recordEvent($this->event, $identifier, Auth::user(), $session);

        unset($this->registrations, $this->counts, $this->sessions, $this->requiredSessionIds);

        $variant = $result['ok']
            ? 'success'
            : (($result['status'] ?? '') === 'duplicate' ? 'warning' : 'danger');

        $this->scanResult($result['message'], $variant);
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

        $window = $this->event->openAttendanceWindow(type: 'in');

        if ($window === null) {
            $this->openOverride($registrationId);

            return;
        }

        $entry = $registration->attendanceEntries()
            ->where('event_id', $this->event->id)
            ->where('period', $window['period'])
            ->first();

        if ($entry?->isTimedOut()) {
            Flux::toast(variant: 'warning', text: __(':name already timed in and out for the :period.', [
                'name' => $registration->user->name,
                'period' => $entry->periodLabel(),
            ]));

            return;
        }

        if ($entry !== null) {
            Flux::toast(variant: 'warning', text: __(':name is already checked in.', ['name' => $registration->user->name]));

            return;
        }

        $this->recordManualCheckIn($registration, 'manual', $window['period']);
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

        $period = $this->nextPeriodForOverride($registration);

        if ($period === null) {
            $this->closeOverride();
            Flux::toast(variant: 'warning', text: __(':name already timed in and out for both periods.', ['name' => $registration->user->name]));

            return;
        }

        $this->recordManualCheckIn($registration, $validated['overrideReason'], $period);

        $this->closeOverride();
    }

    /**
     * Pick the morning or afternoon entry when an officer overrides the clock.
     */
    private function nextPeriodForOverride(Registration $registration): ?string
    {
        $periods = $registration->attendanceEntries()
            ->where('event_id', $this->event->id)
            ->pluck('period')
            ->all();

        $preferred = Carbon::now()->hour < 12 ? 'morning' : 'afternoon';

        if (! in_array($preferred, $periods, true)) {
            return $preferred;
        }

        $other = $preferred === 'morning' ? 'afternoon' : 'morning';

        return in_array($other, $periods, true) ? null : $other;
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

    private function recordManualCheckIn(Registration $registration, string $reason, string $period = 'morning'): void
    {
        $now = now();

        $registration->attendanceEntries()->firstOrCreate(
            ['event_id' => $this->event->id, 'period' => $period],
            ['timed_in_at' => $now, 'timed_in_by' => Auth::id(), 'method' => 'manual'],
        );

        $registration->forceFill([
            'status' => RegistrationStatus::CheckedIn,
            'checked_in_at' => $registration->checked_in_at ?? $now,
            'checked_in_by' => $registration->checked_in_by ?? Auth::id(),
            'check_in_method' => 'manual',
            'checked_out_at' => null,
            'checked_out_by' => null,
            'notes' => $reason,
        ])->save();

        AuditLog::record(
            'registration.checked_in',
            "{$registration->user->name} was manually checked in to {$this->event->title}.",
            $registration,
            ['method' => 'manual', 'reason' => $reason, 'period' => $period],
        );

        unset($this->registrations, $this->counts, $this->sessions, $this->requiredSessionIds);

        Flux::toast(variant: 'success', text: __(':name is checked in.', ['name' => $registration->user->name]));
    }

    public function manualTimeOut(int $registrationId): void
    {
        abort_unless($this->event->canManageAttendance(Auth::user()), 403);

        if (! CheckInThrottle::manual(Auth::user())) {
            Flux::toast(variant: 'danger', text: __('Too many check-in attempts. Wait a minute and try again.'));

            return;
        }

        $registration = $this->findRegistration($registrationId);
        $session = $this->selectedSession();

        if ($this->event->hasSessions() && $session === null) {
            Flux::toast(variant: 'danger', text: __('Choose a session before timing anyone out.'));

            return;
        }

        if ($session !== null) {
            $attendance = $registration->sessionAttendance()
                ->where('event_session_id', $session->id)
                ->first();

            if (! $attendance || $attendance->checked_out_at !== null) {
                Flux::toast(variant: 'warning', text: $attendance?->checked_out_at
                    ? __(':name is already timed out of :session.', ['name' => $registration->user->name, 'session' => $session->title])
                    : __(':name has not timed in to :session yet.', ['name' => $registration->user->name, 'session' => $session->title]));

                return;
            }

            $attendance->update([
                'checked_out_at' => now(),
                'checked_out_by' => Auth::id(),
            ]);

            $registration->forceFill([
                'checked_out_at' => $registration->checked_out_at ?? now(),
                'checked_out_by' => $registration->checked_out_by ?? Auth::id(),
            ])->save();

            AuditLog::record(
                'registration.checked_out',
                "{$registration->user->name} was manually timed out of {$session->title}.",
                $registration,
                ['method' => 'manual', 'session_id' => $session->id],
            );

            unset($this->registrations, $this->counts, $this->sessions, $this->requiredSessionIds);

            Flux::toast(variant: 'success', text: __(':name timed out of :session.', ['name' => $registration->user->name, 'session' => $session->title]));

            return;
        }

        if (! $registration->isCheckedIn() || $registration->isCheckedOut()) {
            Flux::toast(variant: 'warning', text: $registration->isCheckedOut()
                ? __(':name is already timed out.', ['name' => $registration->user->name])
                : __(':name has not timed in yet.', ['name' => $registration->user->name]));

            return;
        }

        $registration->checkOut(Auth::user(), __('Manual time out.'));

        // Close the open morning/afternoon scan entry too, so the next scan
        // starts a fresh time in.
        AttendanceEntry::query()
            ->where('event_id', $this->event->id)
            ->where('registration_id', $registration->id)
            ->whereNull('timed_out_at')
            ->update(['timed_out_at' => now(), 'timed_out_by' => Auth::id()]);

        AuditLog::record(
            'registration.checked_out',
            "{$registration->user->name} was manually timed out of {$this->event->title}.",
            $registration,
            ['method' => 'manual'],
        );

        unset($this->registrations, $this->counts, $this->sessions, $this->requiredSessionIds);

        Flux::toast(variant: 'success', text: __(':name is timed out.', ['name' => $registration->user->name]));
    }

    public function markAllTimedOut(): void
    {
        abort_unless($this->event->canManageAttendance(Auth::user()), 403);

        $now = now();
        $userId = Auth::id();
        $session = $this->selectedSession();
        $count = 0;

        if ($this->event->hasSessions() && $session === null) {
            Flux::toast(variant: 'danger', text: __('Choose a session before timing everyone out.'));

            return;
        }

        $registrations = $this->event->registrations()
            ->with(['sessionAttendance'])
            ->whereIn('status', [RegistrationStatus::Registered, RegistrationStatus::CheckedIn])
            ->get();

        foreach ($registrations as $registration) {
            if ($session !== null) {
                $attendance = $registration->sessionAttendance->firstWhere('event_session_id', $session->id);

                if (! $attendance || $attendance->checked_out_at !== null) {
                    continue;
                }

                $attendance->update([
                    'checked_out_at' => $now,
                    'checked_out_by' => $userId,
                ]);

                $registration->forceFill([
                    'checked_out_at' => $registration->checked_out_at ?? $now,
                    'checked_out_by' => $registration->checked_out_by ?? $userId,
                ])->save();

                $count++;

                continue;
            }

            if (! $registration->isCheckedIn() || $registration->isCheckedOut()) {
                continue;
            }

            $registration->forceFill([
                'checked_out_at' => $now,
                'checked_out_by' => $userId,
            ])->save();

            AttendanceEntry::query()
                ->where('event_id', $this->event->id)
                ->where('registration_id', $registration->id)
                ->whereNull('timed_out_at')
                ->update(['timed_out_at' => $now, 'timed_out_by' => $userId]);

            $count++;
        }

        if ($count > 0) {
            AuditLog::record(
                'registration.checked_out.bulk',
                "{$count} attendee(s) were marked as timed out for {$this->event->title}.",
                $this->event,
                ['count' => $count, 'session_id' => $session?->id, 'method' => 'manual_bulk'],
            );
        }

        unset($this->registrations, $this->counts, $this->sessions, $this->requiredSessionIds);

        Flux::toast(
            variant: $count > 0 ? 'success' : 'warning',
            text: $count > 0
                ? __(':count attendee(s) marked as timed out.', ['count' => $count])
                : __('No checked-in attendees needed time out.'),
        );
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

            <flux:button variant="ghost" icon="arrow-down-tray" :href="route('events.attendance.report', ['event' => $event, 'q' => $search ?: null, 'status' => $statusFilter ?: null, 'attendance' => $attendanceFilter ?: null])">
                {{ __('Export CSV') }}
            </flux:button>

            @if (auth()->user()?->isAdmin())
                <flux:modal.trigger name="scan-attendee">
                    <flux:button variant="primary" icon="qr-code">{{ __('Scan QR') }}</flux:button>
                </flux:modal.trigger>
            @endif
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

                <flux:select wire:model.live="attendanceFilter" class="w-full sm:w-48">
                    <flux:select.option value="">{{ __('All attendance') }}</flux:select.option>
                    <flux:select.option value="timed_in">{{ __('Timed in only') }}</flux:select.option>
                    <flux:select.option value="timed_out">{{ __('Timed out') }}</flux:select.option>
                    <flux:select.option value="not_timed_in">{{ __('Not timed in') }}</flux:select.option>
                </flux:select>

                @if ($search !== '' || $statusFilter !== '' || $attendanceFilter !== '')
                    <flux:button variant="ghost" wire:click="clearFilters">
                        {{ __('Clear filters') }}
                    </flux:button>
                @endif

                @if (($pendingTimeOut = $this->pendingTimeOutCount()) > 0)
                    <flux:button
                        variant="outline"
                        icon="arrow-right-end-on-rectangle"
                        wire:click="markAllTimedOut"
                        wire:confirm="{{ __('Mark all checked-in attendees as timed out for the current event/session?') }}"
                        class="w-full sm:w-auto"
                    >
                        {{ __('Time out all (:count)', ['count' => $pendingTimeOut]) }}
                    </flux:button>
                @endif
            </div>

            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('Attendee') }}</flux:table.column>
                    <flux:table.column>{{ __('Status') }}</flux:table.column>
                    @if ($this->sessions->isNotEmpty())
                        <flux:table.column>{{ __('Sessions') }}</flux:table.column>
                    @endif
                    @if ($this->sessions->isNotEmpty())
                        <flux:table.column>{{ __('Time in') }}</flux:table.column>
                        <flux:table.column>{{ __('Time out') }}</flux:table.column>
                    @else
                        <flux:table.column>{{ __('Morning in') }}</flux:table.column>
                        <flux:table.column>{{ __('Morning out') }}</flux:table.column>
                        <flux:table.column>{{ __('Afternoon in') }}</flux:table.column>
                        <flux:table.column>{{ __('Afternoon out') }}</flux:table.column>
                    @endif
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
                            $selectedAttendance = $this->selectedSession !== null
                                ? $registration->sessionAttendance->firstWhere('event_session_id', $this->selectedSession->id)
                                : null;
                            $displayTimeIn = $selectedAttendance?->checked_in_at ?? $registration->checked_in_at;
                            $displayTimeOut = $selectedAttendance?->checked_out_at ?? $registration->checked_out_at;
                            $entries = $registration->attendanceEntries->keyBy('period');
                            $hasOpenEntry = $entries->contains(fn ($entry): bool => $entry->timed_out_at === null)
                                || ($entries->isEmpty() && $registration->isCheckedIn() && ! $registration->isCheckedOut());
                            $canTimeOut = $this->selectedSession !== null
                                ? ($selectedAttendance !== null && $selectedAttendance->checked_out_at === null)
                                : $hasOpenEntry;
                            $canTimeIn = ! $hasOpenEntry && $entries->count() < 2;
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

                            @if ($this->sessions->isNotEmpty())
                                <flux:table.cell>
                                    @if ($displayTimeIn)
                                        <div class="grid">
                                            <span>{{ $displayTimeIn->format('M j, g:i A') }}</span>
                                            <flux:text size="sm">{{ $selectedAttendance?->checkedInBy?->name ?? $registration->checkedInBy?->name ?? '—' }}</flux:text>
                                        </div>
                                    @else
                                        <flux:text size="sm">—</flux:text>
                                    @endif
                                </flux:table.cell>

                                <flux:table.cell>
                                    @if ($displayTimeOut)
                                        <div class="grid">
                                            <span>{{ $displayTimeOut->format('M j, g:i A') }}</span>
                                            <flux:text size="sm">{{ $selectedAttendance?->checkedOutBy?->name ?? $registration->checkedOutBy?->name ?? '—' }}</flux:text>
                                        </div>
                                    @else
                                        <flux:text size="sm">—</flux:text>
                                    @endif
                                </flux:table.cell>
                            @else
                                @foreach (['morning', 'afternoon'] as $period)
                                    @php($entry = $entries->get($period))

                                    <flux:table.cell wire:key="{{ $registration->id }}-{{ $period }}-in">
                                        <div class="flex items-center gap-1.5">
                                            <flux:text size="sm">{{ $entry?->timed_in_at?->format('g:i A') ?? '—' }}</flux:text>

                                            @if ($entry?->isEarly())
                                                <flux:badge color="blue" size="sm">{{ __('Early') }}</flux:badge>
                                            @elseif ($entry?->isLate())
                                                <flux:badge color="amber" size="sm">{{ __('Late') }}</flux:badge>
                                            @endif
                                        </div>
                                    </flux:table.cell>

                                    <flux:table.cell wire:key="{{ $registration->id }}-{{ $period }}-out">
                                        <div class="flex items-center gap-1.5">
                                            <flux:text size="sm">{{ $entry?->timed_out_at?->format('g:i A') ?? '—' }}</flux:text>

                                            @if ($entry?->isEarlyTimeOut())
                                                <flux:badge color="blue" size="sm">{{ __('Early') }}</flux:badge>
                                            @elseif ($entry?->isLateTimeOut())
                                                <flux:badge color="amber" size="sm">{{ __('Late') }}</flux:badge>
                                            @endif
                                        </div>
                                    </flux:table.cell>
                                @endforeach
                            @endif

                            <flux:table.cell class="text-end">
                                <div class="flex flex-wrap justify-end gap-2">
                                    @if (auth()->user()?->isAdmin() && $registration->user->student)
                                        <flux:button size="sm" variant="ghost" icon="clock" :href="route('admin.students.attendance', $registration->user->student)" wire:navigate>
                                            {{ __('History') }}
                                        </flux:button>
                                    @endif

                                    @if ($registration->isPending())
                                        <flux:button size="sm" variant="primary" wire:click="approve({{ $registration->id }})">
                                            {{ __('Approve') }}
                                        </flux:button>

                                        <flux:button size="sm" variant="ghost" wire:click="openReject({{ $registration->id }})">
                                            {{ __('Reject') }}
                                        </flux:button>
                                    @elseif ($registration->isWaitlisted())
                                        <flux:button size="sm" variant="primary" wire:click="promote({{ $registration->id }})">
                                            {{ __('Promote') }}
                                        </flux:button>
                                    @elseif (auth()->user()?->isAdmin() && $this->sessions->isNotEmpty() && $this->selectedSession !== null && ! $attendedSelected)
                                        <flux:button
                                            size="sm"
                                            :variant="$sessionOpen ? 'primary' : 'ghost'"
                                            wire:click="manualCheckIn({{ $registration->id }})"
                                        >
                                            {{ $sessionOpen ? __('Check in') : __('Check in (override)') }}
                                        </flux:button>
                                    @elseif ($this->sessions->isNotEmpty() && $this->selectedSession !== null && $canTimeOut)
                                        <flux:button size="sm" variant="primary" wire:click="manualTimeOut({{ $registration->id }})">
                                            {{ __('Time out') }}
                                        </flux:button>
                                    @elseif ($completedSessions && $event->hasEnded())
                                        <flux:button size="sm" variant="ghost" icon="arrow-down-tray" :href="route('certificates.download', $registration)">
                                            {{ __('Certificate') }}
                                        </flux:button>
                                    @elseif ($this->sessions->isEmpty() && $canTimeOut)
                                        <flux:button size="sm" variant="primary" wire:click="manualTimeOut({{ $registration->id }})">
                                            {{ __('Time out') }}
                                        </flux:button>
                                    @elseif (auth()->user()?->isAdmin() && $this->sessions->isEmpty() && $canTimeIn && $registration->isActive())
                                        <flux:button size="sm" wire:click="manualCheckIn({{ $registration->id }})">
                                            {{ __('Check in') }}
                                        </flux:button>
                                    @endif
                                </div>
                            </flux:table.cell>
                        </flux:table.row>
                    @empty
                        <flux:table.row>
                            <flux:table.cell colspan="{{ $this->sessions->isNotEmpty() ? 6 : 7 }}">
                                <flux:text>{{ __('No attendees match this view yet.') }}</flux:text>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforelse
                </flux:table.rows>
            </flux:table>
        </section>

        <aside class="space-y-4">
            @if (auth()->user()?->isAdmin())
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
            @endif

            <div class="space-y-2 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                <flux:heading level="2" size="sm">{{ __('Check-in window') }}</flux:heading>

                @if ($this->selectedSession !== null)
                    <flux:text size="sm" class="font-medium">{{ $this->selectedSession->title }}</flux:text>
                    <flux:text size="sm">
                        {{ $this->selectedSession->checkInOpensAt()->format('M j, g:i A') }} – {{ $this->selectedSession->checkInClosesAt()->format('M j, g:i A') }}
                    </flux:text>
                @else
                    <div class="space-y-1">
                        @foreach ($event->attendanceWindows() as $window)
                            <flux:text size="sm" wire:key="window-{{ $window['period'] }}-{{ $window['type'] }}">
                                {{ $window['label'] }}: {{ $window['opens']->format('M j, g:i A') }} – {{ $window['closes']->format('g:i A') }}
                            </flux:text>
                        @endforeach
                    </div>
                @endif

                <flux:text size="sm">
                    {{ __('Scanner accepts student permanent QR or event ticket QR. First scan = Time In, second = Time Out. Duplicate same action is blocked.') }}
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
                        {{ __('Scan a student permanent QR or registration QR for time in/out in :session. Students can also self-scan the event QR below.', ['session' => $this->selectedSession->title]) }}
                    @else
                        {{ __('Scan a student permanent QR or registration QR for time in/out. Students can also self-scan the event QR below.') }}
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
                <flux:text size="sm" class="text-zinc-500">{{ __('or scan student permanent QR / attendee ticket') }}</flux:text>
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

            <div class="flex flex-col gap-2 sm:flex-row" x-data="{ manual: '' }">
                <input x-model="manual" type="text" placeholder="{{ __('Enter student no. / QR token') }}" class="w-full rounded-lg border border-zinc-200 px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-900" />
                <flux:button type="button" variant="primary" x-on:click="if (manual.trim()) { $wire.checkInByToken(manual.trim()); manual = ''; }">
                    {{ __('Submit') }}
                </flux:button>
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
