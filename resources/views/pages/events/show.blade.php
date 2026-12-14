<?php

use App\Enums\RegistrationStatus;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\EventSession;
use App\Models\Registration;
use App\Notifications\EventAnnouncementPosted;
use App\Notifications\RegistrationConfirmed;
use App\Support\WaitlistPromoter;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Event details')] class extends Component {
    #[Locked]
    public Event $event;

    public string $announcementTitle = '';

    public string $announcementBody = '';

    public function mount(Event $event): void
    {
        abort_unless($event->isVisibleTo(Auth::user()), 404);

        $this->event = $event;
    }

    /**
     * The sessions (tracks) of this event.
     */
    #[Computed]
    public function sessions(): Collection
    {
        return $this->event->sessions()->withCount('attendance')->get();
    }

    /**
     * The current user's registration for this event, if any.
     */
    #[Computed]
    public function registration(): ?Registration
    {
        return $this->event->registrations()
            ->where('user_id', Auth::id())
            ->first();
    }

    /**
     * The number of people ahead of the current user on the waitlist.
     */
    #[Computed]
    public function waitlistPosition(): ?int
    {
        $registration = $this->registration();

        if ($registration === null || ! $registration->isWaitlisted()) {
            return null;
        }

        return $this->event->registrations()
            ->waitlisted()
            ->where('id', '<', $registration->id)
            ->count() + 1;
    }

    /**
     * The session the student should check in to, if the event uses sessions.
     */
    #[Computed]
    public function checkInSession(): ?EventSession
    {
        if ($this->sessions->isEmpty()) {
            return null;
        }

        return $this->sessions->first(fn (EventSession $session): bool => $session->checkInIsOpen())
            ?? $this->sessions->last();
    }

    public function register(): void
    {
        $user = Auth::user();

        abort_unless($this->event->isVisibleTo($user), 404);

        if (! $this->event->registrationIsOpen()) {
            Flux::toast(variant: 'danger', text: __('Registration is closed for this event.'));

            return;
        }

        $registration = DB::transaction(function () use ($user): ?Registration {
            $event = Event::query()->lockForUpdate()->findOrFail($this->event->id);

            $existing = $event->registrations()->where('user_id', $user->id)->first();

            if ($existing !== null && $existing->isActive()) {
                return null;
            }

            $status = $event->hasCapacity()
                ? RegistrationStatus::Registered
                : RegistrationStatus::Waitlisted;

            if ($existing !== null) {
                $existing->forceFill([
                    'status' => $status,
                    'registered_at' => now(),
                    'checked_in_at' => null,
                    'checked_in_by' => null,
                    'check_in_method' => null,
                    'notes' => null,
                ])->save();

                return $existing;
            }

            return $event->registrations()->create([
                'user_id' => $user->id,
                'status' => $status,
            ]);
        });

        if ($registration === null) {
            Flux::toast(variant: 'warning', text: __('You are already registered for this event.'));

            return;
        }

        AuditLog::record(
            $registration->isWaitlisted() ? 'registration.waitlisted' : 'registration.created',
            "{$user->name} registered for {$this->event->title}.",
            $registration,
        );

        $user->notify(new RegistrationConfirmed($registration));

        unset($this->registration, $this->waitlistPosition, $this->checkInSession);

        Flux::toast(
            variant: $registration->isWaitlisted() ? 'warning' : 'success',
            text: $registration->isWaitlisted()
                ? __('The event is full. You have been added to the waitlist.')
                : __('You are registered. Your QR ticket is ready.'),
        );
    }

    /**
     * The announcements published for this event.
     *
     * @return Collection<int, \App\Models\Announcement>
     */
    #[Computed]
    public function announcements(): Collection
    {
        return $this->event->announcements()->with('author')->published()->get();
    }

    public function publishAnnouncement(): void
    {
        abort_unless($this->event->isManagedBy(Auth::user()), 403);

        $validated = $this->validate([
            'announcementTitle' => ['required', 'string', 'min:3', 'max:120'],
            'announcementBody' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        $announcement = $this->event->announcements()->create([
            'user_id' => Auth::id(),
            'title' => $validated['announcementTitle'],
            'body' => $validated['announcementBody'],
            'published_at' => now(),
        ]);

        AuditLog::record(
            'announcement.published',
            sprintf('%s announced "%s" for %s.', Auth::user()->name, $announcement->title, $this->event->title),
            $announcement,
        );

        $attendees = $this->event->registrations()
            ->whereIn('status', [
                RegistrationStatus::Registered,
                RegistrationStatus::CheckedIn,
                RegistrationStatus::Waitlisted,
            ])
            ->with('user')
            ->get()
            ->pluck('user')
            ->filter()
            ->reject(fn ($user) => $user->id === Auth::id())
            ->unique('id');

        Notification::send($attendees, new EventAnnouncementPosted($this->event, $announcement->title, $announcement->body));

        $this->reset('announcementTitle', 'announcementBody');
        unset($this->announcements);

        Flux::toast(variant: 'success', text: __('Announcement published.'));
    }

    public function deleteAnnouncement(int $announcementId): void
    {
        abort_unless($this->event->isManagedBy(Auth::user()), 403);

        $announcement = $this->event->announcements()->findOrFail($announcementId);
        $title = $announcement->title;

        $announcement->delete();

        AuditLog::record(
            'announcement.deleted',
            sprintf('%s deleted the announcement "%s" for %s.', Auth::user()->name, $title, $this->event->title),
        );

        unset($this->announcements);

        Flux::toast(variant: 'success', text: __('Announcement deleted.'));
    }

    public function cancel(): void
    {
        $registration = $this->registration();

        if ($registration === null || ! $registration->canBeCancelled()) {
            Flux::toast(variant: 'danger', text: __('This registration can no longer be cancelled.'));

            return;
        }

        $registration->update(['status' => RegistrationStatus::Cancelled]);

        AuditLog::record(
            'registration.cancelled',
            sprintf('%s cancelled their registration for %s.', Auth::user()->name, $this->event->title),
            $registration,
        );

        app(WaitlistPromoter::class)->promoteNext($this->event);

        unset($this->registration, $this->waitlistPosition, $this->checkInSession);

        Flux::toast(variant: 'success', text: __('Your registration has been cancelled.'));
    }
}; ?>

<div class="flex w-full flex-1 flex-col gap-6">
    <div>
        <flux:button size="sm" variant="ghost" icon="arrow-left" :href="route('events.browse')" wire:navigate>
            {{ __('All events') }}
        </flux:button>
    </div>

    <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_22rem]">
        <div class="space-y-6">
            <div class="space-y-3">
                <flux:heading level="1">{{ $event->title }}</flux:heading>

                <div class="flex flex-wrap gap-x-6 gap-y-2">
                    <flux:text class="flex items-center gap-2">
                        <flux:icon.calendar-days variant="micro" class="text-zinc-400" />
                        {{ $event->starts_at->format('l, F j, Y') }}
                        @if ($event->ends_at)
                            <span class="text-zinc-400">·</span>
                            {{ $event->starts_at->format('g:i A') }} – {{ $event->ends_at->format('g:i A') }}
                        @else
                            <span class="text-zinc-400">·</span>
                            {{ $event->starts_at->format('g:i A') }}
                        @endif
                    </flux:text>

                    <flux:text class="flex items-center gap-2">
                        <flux:icon.map-pin variant="micro" class="text-zinc-400" />
                        {{ $event->venue }}
                    </flux:text>
                </div>

                <flux:text size="sm">
                    {{ __('Organized by :name', ['name' => $event->organizer->name]) }}
                </flux:text>

                <div class="flex flex-wrap gap-2 pt-1">
                    <flux:button
                        size="sm"
                        variant="ghost"
                        icon="calendar-days"
                        :href="route('events.calendar.event', $event)"
                    >
                        {{ __('Add to calendar') }}
                    </flux:button>
                </div>
            </div>

            @if ($event->description)
                <div class="space-y-2">
                    <flux:heading level="2">{{ __('About this event') }}</flux:heading>
                    <flux:text class="whitespace-pre-line">{{ $event->description }}</flux:text>
                </div>
            @endif

            @if ($event->isManagedBy(auth()->user()))
                <form wire:submit="publishAnnouncement" class="space-y-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                    <flux:heading level="2">{{ __('Post an announcement') }}</flux:heading>

                    <flux:input
                        wire:model="announcementTitle"
                        :label="__('Title')"
                        maxlength="120"
                        required
                    />

                    <flux:textarea
                        wire:model="announcementBody"
                        :label="__('Message')"
                        rows="3"
                        maxlength="2000"
                        required
                    />

                    <flux:button type="submit" variant="primary" icon="megaphone">
                        {{ __('Publish') }}
                    </flux:button>
                </form>
            @endif

            @if ($this->announcements->isNotEmpty())
                <div class="space-y-3">
                    <flux:heading level="2">{{ __('Announcements') }}</flux:heading>

                    @foreach ($this->announcements as $announcement)
                        <div class="space-y-1 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                            <div class="flex items-start justify-between gap-3">
                                <flux:heading size="sm">{{ $announcement->title }}</flux:heading>

                                @if ($event->isManagedBy(auth()->user()))
                                    <flux:button
                                        size="sm"
                                        variant="ghost"
                                        icon="trash"
                                        wire:click="deleteAnnouncement({{ $announcement->id }})"
                                        wire:confirm="{{ __('Delete this announcement?') }}"
                                    />
                                @endif
                            </div>

                            <flux:text size="sm" class="whitespace-pre-line">{{ $announcement->body }}</flux:text>

                            <flux:text size="sm" class="text-zinc-500">
                                {{ $announcement->author?->name ?? __('Organizer') }} · {{ $announcement->published_at->format('M j, Y g:i A') }}
                            </flux:text>
                        </div>
                    @endforeach
                </div>
            @endif

            <div class="grid gap-4 sm:grid-cols-2">
                <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                    <flux:text size="sm">{{ __('Registration closes') }}</flux:text>
                    <flux:heading size="sm" class="mt-1">
                        {{ $event->registrationClosesAt()->format('M j, Y g:i A') }}
                    </flux:heading>
                </div>

                <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                    <flux:text size="sm">{{ __('Capacity') }}</flux:text>
                    <flux:heading size="sm" class="mt-1">
                        @if ($event->max_participants !== null)
                            {{ __(':registered of :max slots taken', ['registered' => $event->registeredCount(), 'max' => $event->max_participants]) }}
                        @else
                            {{ __(':registered registered', ['registered' => $event->registeredCount()]) }}
                        @endif
                    </flux:heading>
                </div>
            </div>

            @if ($this->sessions->isNotEmpty())
                <div class="space-y-3">
                    <flux:heading level="2">{{ __('Sessions') }}</flux:heading>

                    <div class="divide-y divide-zinc-200 rounded-xl border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700">
                        @foreach ($this->sessions as $session)
                            <div class="flex flex-wrap items-start justify-between gap-3 p-4" wire:key="session-{{ $session->id }}">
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
                                </div>

                                @if ($session->attendance_count > 0 && $event->canManageAttendance(auth()->user()))
                                    <flux:text size="sm" class="text-zinc-500">
                                        {{ __(':count checked in', ['count' => $session->attendance_count]) }}
                                    </flux:text>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif

            @if ($event->officers->isNotEmpty())
                <div class="space-y-2">
                    <flux:heading level="2">{{ __('Attendance officers') }}</flux:heading>
                    <div class="flex flex-wrap gap-2">
                        @foreach ($event->officers as $officer)
                            <flux:badge :key="$officer->id" color="zinc">{{ $officer->name }}</flux:badge>
                        @endforeach
                    </div>
                </div>
            @endif

            @if ($event->canManageAttendance(auth()->user()))
                <div class="flex flex-wrap gap-2 border-t border-zinc-200 pt-4 dark:border-zinc-700">
                    <flux:button variant="primary" icon="qr-code" :href="route('events.attendees', $event)" wire:navigate>
                        {{ __('Manage attendance') }}
                    </flux:button>

                    <flux:button variant="ghost" icon="chart-bar" :href="route('events.insights', $event)" wire:navigate>
                        {{ __('Insights') }}
                    </flux:button>

                    @if ($event->isManagedBy(auth()->user()))
                        <flux:button variant="ghost" icon="calendar-days" :href="route('events.sessions', $event)" wire:navigate>
                            {{ __('Sessions') }}
                        </flux:button>

                        <flux:button variant="ghost" icon="link" :href="route('events.registration', $event)" wire:navigate>
                            {{ __('Signup link') }}
                        </flux:button>

                        <flux:button variant="ghost" icon="academic-cap" :href="route('events.certificate', $event)" wire:navigate>
                            {{ __('Certificate') }}
                        </flux:button>
                    @endif

                    @if ($event->isEditable(auth()->user()))
                        <flux:button variant="ghost" icon="pencil-square" :href="route('events.edit', $event)" wire:navigate>
                            {{ __('Edit event') }}
                        </flux:button>
                    @endif
                </div>
            @endif
        </div>

        <aside class="order-first space-y-4 lg:order-last">
            @php($registration = $this->registration())

            <div class="rounded-xl border border-zinc-200 p-5 dark:border-zinc-700">
                @if ($registration === null || in_array($registration->status, [RegistrationStatus::Cancelled, RegistrationStatus::Rejected], true))
                    <div class="space-y-4">
                        <flux:heading level="2">{{ __('Registration') }}</flux:heading>

                        @if ($registration?->status === RegistrationStatus::Rejected)
                            <flux:callout variant="danger" icon="x-circle">
                                <flux:callout.text>
                                    {{ __('Your signup for this event was not approved. Contact the organizer if you believe this was a mistake.') }}
                                </flux:callout.text>
                            </flux:callout>
                        @endif

                        @if ($event->registrationIsOpen())
                            <flux:text size="sm">
                                {{ __('Register to reserve a slot and receive a personal QR ticket for check-in.') }}
                            </flux:text>

                            <flux:button variant="primary" class="w-full" wire:click="register">
                                {{ $event->hasCapacity() ? __('Register for this event') : __('Join the waitlist') }}
                            </flux:button>
                        @else
                            <flux:callout variant="warning" icon="lock-closed">
                                <flux:callout.text>
                                    {{ __('Registration is closed. Contact the organizer if you still need to attend.') }}
                                </flux:callout.text>
                            </flux:callout>
                        @endif

                        @if ($registration?->status === RegistrationStatus::Cancelled)
                            <flux:text size="sm">{{ __('Your previous registration was cancelled.') }}</flux:text>
                        @endif
                    </div>
                @elseif ($registration->isPending())
                    <div class="space-y-4">
                        <div class="flex items-center justify-between gap-2">
                            <flux:heading level="2">{{ __('Approval') }}</flux:heading>
                            <flux:badge :color="$registration->status->color()" size="sm">
                                {{ $registration->status->label() }}
                            </flux:badge>
                        </div>

                        <flux:text size="sm">
                            {{ __('Your signup is waiting for an organizer or officer to approve it. You will get an email once a decision is made.') }}
                        </flux:text>

                        @if ($registration->canBeCancelled())
                            <flux:button variant="ghost" class="w-full" wire:click="cancel" wire:confirm="{{ __('Withdraw your signup?') }}">
                                {{ __('Withdraw signup') }}
                            </flux:button>
                        @endif
                    </div>
                @elseif ($registration->isWaitlisted())
                    <div class="space-y-4">
                        <div class="flex items-center justify-between gap-2">
                            <flux:heading level="2">{{ __('Waitlist') }}</flux:heading>
                            <flux:badge :color="$registration->status->color()" size="sm">
                                {{ $registration->status->label() }}
                            </flux:badge>
                        </div>

                        <flux:text size="sm">
                            {{ __('The event is full. You are number :position on the waitlist.', ['position' => $this->waitlistPosition()]) }}
                        </flux:text>

                        <flux:text size="sm">
                            {{ __('If a slot opens up, you will be moved into it automatically and notified by email.') }}
                        </flux:text>

                        <flux:button variant="ghost" class="w-full" wire:click="cancel" wire:confirm="{{ __('Leave the waitlist?') }}">
                            {{ __('Leave waitlist') }}
                        </flux:button>
                    </div>
                @else
                    <div class="space-y-4">
                        <div class="flex items-center justify-between gap-2">
                            <flux:heading level="2">{{ __('Your ticket') }}</flux:heading>
                            <flux:badge :color="$registration->status->color()" size="sm">
                                {{ $registration->status->label() }}
                            </flux:badge>
                        </div>

                        <div class="rounded-lg bg-white p-4 ring-1 ring-zinc-200">
                            <div class="mx-auto w-full max-w-[220px]">
                                {!! \App\Support\QrCode::svg($registration->qrUrl(), 220) !!}
                            </div>
                        </div>

                        <flux:text size="sm" class="text-center">
                            {{ __('Show this QR to an attendance officer at the door.') }}
                        </flux:text>

                        @if (! $event->hasEnded() || $event->hasRemainingAttendanceWindow())
                            <div x-data="ticketScanner()" class="space-y-2">
                                {{-- Live scanner: works over HTTPS (the tunnel) and on localhost. --}}
                                <div x-show="cameraAvailable" class="space-y-2">
                                    <div class="relative overflow-hidden rounded-lg" x-bind:class="starting && 'min-h-48'">
                                        <div id="ticket-qr-reader" wire:ignore class="[&_video]:w-full"></div>

                                        <div
                                            x-cloak
                                            x-show="starting"
                                            class="absolute inset-0 z-10 flex items-center justify-center gap-2 bg-zinc-50/95 text-sm text-zinc-600 dark:bg-zinc-900/95 dark:text-zinc-300"
                                        >
                                            <flux:icon.loading variant="mini" />
                                            <span>{{ __('Starting camera...') }}</span>
                                        </div>
                                    </div>

                                    <flux:button variant="primary" class="w-full" icon="camera" type="button" x-on:click="running ? stop() : start()" x-bind:disabled="starting">
                                        <span x-show="! running">{{ __('Scan QR code') }}</span>
                                        <span x-cloak x-show="running">{{ __('Stop scanning') }}</span>
                                    </flux:button>
                                </div>

                                {{-- Plain http:// blocks the camera, so photograph the code instead. --}}
                                <div x-show="! cameraAvailable" class="space-y-2">
                                    <input
                                        type="file"
                                        accept="image/*"
                                        capture="environment"
                                        class="hidden"
                                        x-ref="photo"
                                        x-on:change="handlePhoto"
                                    />

                                    <flux:button variant="primary" class="w-full" icon="camera" type="button" x-on:click="$refs.photo.click()" x-bind:disabled="busy">
                                        <span x-show="! busy">{{ __('Scan QR code') }}</span>
                                        <span x-cloak x-show="busy">{{ __('Reading photo...') }}</span>
                                    </flux:button>
                                </div>

                                <flux:text x-cloak x-show="error" x-text="error" class="text-red-600 dark:text-red-400"></flux:text>
                            </div>

                            @if (! $event->hasSessions())
                                <div class="space-y-1 rounded-lg bg-zinc-50 p-3 dark:bg-zinc-900">
                                    <flux:text size="sm" class="font-medium">{{ __('Attendance windows') }}</flux:text>

                                    @foreach ($event->attendanceWindows() as $window)
                                        <flux:text size="sm" wire:key="ticket-window-{{ $window['period'] }}-{{ $window['type'] }}">
                                            {{ $window['label'] }}: {{ $window['opens']->format('g:i A') }} – {{ $window['closes']->format('g:i A') }}
                                        </flux:text>
                                    @endforeach

                                    <flux:text size="sm">
                                        {{ __('Scan the event QR to time in. A time in after its window is recorded as late. Time out needs its own window.') }}
                                    </flux:text>
                                </div>
                            @endif
                        @endif

                        @if ($registration->isCheckedIn())
                            <flux:callout variant="success" icon="check-circle">
                                <flux:callout.text>
                                    {{ __('Checked in at :time.', ['time' => $registration->checked_in_at?->format('M j, g:i A')]) }}
                                </flux:callout.text>
                            </flux:callout>

                            @if ($event->hasEnded())
                                <flux:button variant="primary" class="w-full" icon="arrow-down-tray" :href="route('certificates.download', $registration)">
                                    {{ __('Download certificate') }}
                                </flux:button>

                                <div class="border-t border-zinc-200 pt-4 dark:border-zinc-700">
                                    <livewire:feedback-form :registration="$registration" />
                                </div>
                            @else
                                <flux:text size="sm" class="text-center">
                                    {{ __('Your certificate unlocks when the event ends.') }}
                                </flux:text>
                            @endif
                        @else
                            <flux:button variant="ghost" class="w-full" wire:click="cancel" wire:confirm="{{ __('Cancel your registration?') }}">
                                {{ __('Cancel registration') }}
                            </flux:button>
                        @endif
                    </div>
                @endif
            </div>
        </aside>
    </div>
</div>
