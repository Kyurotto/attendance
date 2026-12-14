<?php

use App\Enums\RegistrationStatus;
use App\Models\Event;
use App\Models\EventFeedback;
use App\Models\Registration;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Event insights')] class extends Component {
    #[Locked]
    public Event $event;

    public function mount(Event $event): void
    {
        abort_unless($event->canManageAttendance(Auth::user()), 403);

        $this->event = $event;
    }

    /**
     * Attendance totals, the per-department breakdown and the hourly check-in timeline.
     *
     * @return array{
     *     totals: array{registered: int, checked_in: int, waitlisted: int, cancelled: int, active: int, capacity: int|null, fill_rate: int|null, attendance_rate: int},
     *     departments: array<int, array{code: string, total: int, checked_in: int, rate: int}>,
     *     timeline: array<int, array{hour: string, count: int, percent: int}>
     * }
     */
    #[Computed]
    public function report(): array
    {
        $registrations = $this->event->registrations()
            ->with(['user.student.department'])
            ->get();

        $registered = $registrations->filter(fn (Registration $registration): bool => $registration->status === RegistrationStatus::Registered);
        $checkedIn = $registrations->filter(fn (Registration $registration): bool => $registration->status === RegistrationStatus::CheckedIn);
        $timedOut = $registrations->filter(fn (Registration $registration): bool => $registration->checked_out_at !== null);
        $active = $registered->count() + $checkedIn->count();
        $capacity = $this->event->max_participants;

        $departments = $registrations
            ->groupBy(fn (Registration $registration): string => $registration->user->student?->department?->code ?? 'Unassigned')
            ->map(function ($group, string $code): array {
                $groupCheckedIn = $group->filter(fn (Registration $registration): bool => $registration->status === RegistrationStatus::CheckedIn)->count();

                return [
                    'code' => $code,
                    'total' => $group->count(),
                    'checked_in' => $groupCheckedIn,
                    'rate' => $group->count() > 0 ? (int) round($groupCheckedIn / $group->count() * 100) : 0,
                ];
            })
            ->sortByDesc('total')
            ->values()
            ->all();

        $timeline = $checkedIn
            ->filter(fn (Registration $registration): bool => $registration->checked_in_at !== null)
            ->groupBy(fn (Registration $registration): string => $registration->checked_in_at->format('H:00'))
            ->sortKeys();

        $peak = $timeline->max(fn ($group): int => $group->count()) ?: 1;

        return [
            'totals' => [
                'registered' => $registered->count(),
                'checked_in' => $checkedIn->count(),
                'timed_out' => $timedOut->count(),
                'waitlisted' => $registrations->filter(fn (Registration $registration): bool => $registration->status === RegistrationStatus::Waitlisted)->count(),
                'cancelled' => $registrations->filter(fn (Registration $registration): bool => $registration->status === RegistrationStatus::Cancelled)->count(),
                'active' => $active,
                'capacity' => $capacity,
                'fill_rate' => $capacity !== null && $capacity > 0 ? (int) round($active / $capacity * 100) : null,
                'attendance_rate' => $active > 0 ? (int) round($checkedIn->count() / $active * 100) : 0,
                'timeout_rate' => $checkedIn->count() > 0 ? (int) round($timedOut->count() / $checkedIn->count() * 100) : 0,
            ],
            'departments' => $departments,
            'timeline' => $timeline
                ->map(fn ($group, string $hour): array => [
                    'hour' => $hour,
                    'count' => $group->count(),
                    'percent' => (int) round($group->count() / $peak * 100),
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * Per-session attendance totals.
     *
     * @return array<int, array{id: int, title: string, required: bool, starts_at: string, attended: int, total: int, rate: int}>
     */
    #[Computed]
    public function sessions(): array
    {
        $active = $this->report['totals']['active'];

        return $this->event->sessions()
            ->withCount('attendance')
            ->get()
            ->map(fn ($session): array => [
                'id' => $session->id,
                'title' => $session->title,
                'required' => $session->is_required,
                'starts_at' => $session->starts_at->format('M j, g:i A'),
                'attended' => $session->attendance_count,
                'total' => $active,
                'rate' => $active > 0 ? (int) round($session->attendance_count / $active * 100) : 0,
            ])
            ->values()
            ->all();
    }

    /**
     * The post-event ratings and comments left by checked-in attendees.
     *
     * @return array{
     *     count: int,
     *     average: float|null,
     *     response_rate: int,
     *     distribution: array<int, array{stars: int, count: int, percent: int}>,
     *     comments: array<int, array{rating: int, comment: string, created_at: string|null}>
     * }
     */
    #[Computed]
    public function feedback(): array
    {
        $feedback = $this->event->feedback()->get();
        $count = $feedback->count();
        $checkedIn = $this->event->checkedInCount();
        $peak = max($count, 1);

        return [
            'count' => $count,
            'average' => $count > 0 ? round((float) $feedback->avg('rating'), 1) : null,
            'response_rate' => $checkedIn > 0 ? (int) round($count / $checkedIn * 100) : 0,
            'distribution' => collect(range(EventFeedback::MAX_RATING, EventFeedback::MIN_RATING))
                ->map(function (int $stars) use ($feedback, $peak): array {
                    $total = $feedback->filter(fn (EventFeedback $item): bool => $item->rating === $stars)->count();

                    return [
                        'stars' => $stars,
                        'count' => $total,
                        'percent' => (int) round($total / $peak * 100),
                    ];
                })
                ->all(),
            'comments' => $feedback
                ->filter(fn (EventFeedback $item): bool => filled($item->comment))
                ->sortByDesc('created_at')
                ->map(fn (EventFeedback $item): array => [
                    'rating' => $item->rating,
                    'comment' => (string) $item->comment,
                    'created_at' => $item->created_at?->format('M j, Y'),
                ])
                ->values()
                ->all(),
        ];
    }
}; ?>

<div class="flex w-full flex-1 flex-col gap-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div class="space-y-1">
            <flux:button size="sm" variant="ghost" icon="arrow-left" :href="route('events.attendees', $event)" wire:navigate>
                {{ __('Attendees') }}
            </flux:button>

            <flux:heading level="1">{{ __('Insights') }}</flux:heading>
            <flux:subheading>{{ $event->title }} · {{ $event->starts_at->format('M j, Y g:i A') }}</flux:subheading>
        </div>

        <div class="flex flex-wrap gap-2">
            <flux:button variant="ghost" icon="arrow-down-tray" :href="route('events.attendance.report', $event)">
                {{ __('Export CSV') }}
            </flux:button>

            <flux:button variant="primary" icon="document-text" :href="route('events.attendance.report', ['event' => $event, 'format' => 'pdf'])">
                {{ __('Export PDF') }}
            </flux:button>
        </div>
    </div>

    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
        <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:text size="sm">{{ __('Registered') }}</flux:text>
            <div class="mt-1 text-2xl font-semibold">{{ $this->report['totals']['active'] }}</div>
        </div>

        <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:text size="sm">{{ __('Checked in') }}</flux:text>
            <div class="mt-1 text-2xl font-semibold">{{ $this->report['totals']['checked_in'] }}</div>
        </div>

        <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:text size="sm">{{ __('Timed out') }}</flux:text>
            <div class="mt-1 text-2xl font-semibold">{{ $this->report['totals']['timed_out'] }}</div>
            <flux:text size="sm">{{ $this->report['totals']['timeout_rate'] }}% {{ __('of checked-in') }}</flux:text>
        </div>

        <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:text size="sm">{{ __('Attendance rate') }}</flux:text>
            <div class="mt-1 text-2xl font-semibold">{{ $this->report['totals']['attendance_rate'] }}%</div>
        </div>

        <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:text size="sm">{{ __('Capacity filled') }}</flux:text>
            <div class="mt-1 text-2xl font-semibold">
                @if ($this->report['totals']['fill_rate'] !== null)
                    {{ $this->report['totals']['fill_rate'] }}%
                @else
                    —
                @endif
            </div>
        </div>
    </div>

    <div class="grid gap-6 lg:grid-cols-2">
        <section class="space-y-4">
            <div>
                <flux:heading level="2">{{ __('By department') }}</flux:heading>
                <flux:subheading>{{ __('Registered attendees and their check-in rate.') }}</flux:subheading>
            </div>

            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('Department') }}</flux:table.column>
                    <flux:table.column>{{ __('Registered') }}</flux:table.column>
                    <flux:table.column>{{ __('Checked in') }}</flux:table.column>
                    <flux:table.column>{{ __('Rate') }}</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @forelse ($this->report['departments'] as $row)
                        <flux:table.row :key="$row['code']">
                            <flux:table.cell class="font-medium">{{ $row['code'] }}</flux:table.cell>
                            <flux:table.cell>{{ $row['total'] }}</flux:table.cell>
                            <flux:table.cell>{{ $row['checked_in'] }}</flux:table.cell>
                            <flux:table.cell>{{ $row['rate'] }}%</flux:table.cell>
                        </flux:table.row>
                    @empty
                        <flux:table.row>
                            <flux:table.cell colspan="4">
                                <flux:text>{{ __('No registrations yet.') }}</flux:text>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforelse
                </flux:table.rows>
            </flux:table>
        </section>

        <section class="space-y-4">
            <div>
                <flux:heading level="2">{{ __('Check-ins by hour') }}</flux:heading>
                <flux:subheading>{{ __('When attendees arrived at the venue.') }}</flux:subheading>
            </div>

            <div class="space-y-3">
                @forelse ($this->report['timeline'] as $row)
                    <div class="flex items-center gap-3" :key="$row['hour']">
                        <flux:text size="sm" class="w-14 shrink-0 tabular-nums">{{ $row['hour'] }}</flux:text>

                        <div class="h-3 flex-1 overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-800">
                            <div
                                class="h-full rounded-full bg-blue-600 dark:bg-blue-500"
                                style="width: {{ max($row['percent'], 2) }}%"
                            ></div>
                        </div>

                        <flux:text size="sm" class="w-8 shrink-0 text-end tabular-nums">{{ $row['count'] }}</flux:text>
                    </div>
                @empty
                    <flux:callout variant="secondary" icon="information-circle">
                        <flux:callout.text>{{ __('No check-ins recorded yet.') }}</flux:callout.text>
                    </flux:callout>
                @endforelse
            </div>

            <div class="space-y-2 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                <flux:heading level="2" size="sm">{{ __('Waitlist and withdrawals') }}</flux:heading>

                <div class="flex items-center justify-between">
                    <flux:text size="sm">{{ __('Waitlisted') }}</flux:text>
                    <flux:text size="sm">{{ $this->report['totals']['waitlisted'] }}</flux:text>
                </div>

                <div class="flex items-center justify-between">
                    <flux:text size="sm">{{ __('Cancelled') }}</flux:text>
                    <flux:text size="sm">{{ $this->report['totals']['cancelled'] }}</flux:text>
                </div>

                <div class="flex items-center justify-between">
                    <flux:text size="sm">{{ __('Not checked in') }}</flux:text>
                    <flux:text size="sm">{{ $this->report['totals']['registered'] }}</flux:text>
                </div>
            </div>
        </section>
    </div>

    @if ($this->sessions !== [])
        <section class="space-y-4">
            <div>
                <flux:heading level="2">{{ __('By session') }}</flux:heading>
                <flux:subheading>{{ __('Attendance for each track, compared with active registrations.') }}</flux:subheading>
            </div>

            <flux:table>
                <flux:table.columns>
                    <flux:table.column>{{ __('Session') }}</flux:table.column>
                    <flux:table.column>{{ __('Starts') }}</flux:table.column>
                    <flux:table.column>{{ __('Requirement') }}</flux:table.column>
                    <flux:table.column>{{ __('Checked in') }}</flux:table.column>
                    <flux:table.column>{{ __('Rate') }}</flux:table.column>
                </flux:table.columns>

                <flux:table.rows>
                    @foreach ($this->sessions as $row)
                        <flux:table.row :key="$row['id']">
                            <flux:table.cell class="font-medium">{{ $row['title'] }}</flux:table.cell>
                            <flux:table.cell>{{ $row['starts_at'] }}</flux:table.cell>
                            <flux:table.cell>
                                <flux:badge :color="$row['required'] ? 'blue' : 'zinc'" size="sm">
                                    {{ $row['required'] ? __('Required') : __('Optional') }}
                                </flux:badge>
                            </flux:table.cell>
                            <flux:table.cell>{{ $row['attended'] }} / {{ $row['total'] }}</flux:table.cell>
                            <flux:table.cell>{{ $row['rate'] }}%</flux:table.cell>
                        </flux:table.row>
                    @endforeach
                </flux:table.rows>
            </flux:table>
        </section>
    @endif

    <section class="space-y-4">
        <div class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <flux:heading level="2">{{ __('Attendee feedback') }}</flux:heading>
                <flux:subheading>
                    {{ __('Anonymous ratings and comments from checked-in attendees.') }}
                </flux:subheading>
            </div>

            @if ($this->feedback['average'] !== null)
                <div class="flex items-center gap-3">
                    <span class="text-3xl font-semibold tabular-nums">{{ number_format($this->feedback['average'], 1) }}</span>

                    <div class="space-y-1">
                        <div class="flex items-center gap-0.5 text-amber-500">
                            @foreach (range(1, 5) as $star)
                                <flux:icon.star :variant="$this->feedback['average'] >= $star ? 'solid' : 'outline'" class="size-4" />
                            @endforeach
                        </div>

                        <flux:text size="sm" class="text-zinc-500">
                            {{ __(':count responses', ['count' => $this->feedback['count']]) }} ·
                            {{ __(':rate% of attendees', ['rate' => $this->feedback['response_rate']]) }}
                        </flux:text>
                    </div>
                </div>
            @endif
        </div>

        @if ($this->feedback['count'] === 0)
            <flux:callout variant="secondary" icon="information-circle">
                <flux:callout.text>
                    {{ __('No feedback yet. Checked-in attendees can rate the event once it has ended.') }}
                </flux:callout.text>
            </flux:callout>
        @else
            <div class="grid gap-6 lg:grid-cols-2">
                <div class="space-y-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                    <flux:heading level="3" size="sm">{{ __('Rating breakdown') }}</flux:heading>

                    @foreach ($this->feedback['distribution'] as $row)
                        <div class="flex items-center gap-3">
                            <div class="flex w-12 shrink-0 items-center gap-1">
                                <flux:text size="sm" class="tabular-nums">{{ $row['stars'] }}</flux:text>
                                <flux:icon.star variant="solid" class="size-3 text-amber-500" />
                            </div>

                            <div class="h-3 flex-1 overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-800">
                                <div
                                    class="h-full rounded-full bg-amber-500"
                                    style="width: {{ $row['count'] > 0 ? max($row['percent'], 2) : 0 }}%"
                                ></div>
                            </div>

                            <flux:text size="sm" class="w-8 shrink-0 text-end tabular-nums">{{ $row['count'] }}</flux:text>
                        </div>
                    @endforeach
                </div>

                <div class="space-y-3">
                    <flux:heading level="3" size="sm">{{ __('Comments') }}</flux:heading>

                    @forelse ($this->feedback['comments'] as $comment)
                        <div class="space-y-1 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                            <div class="flex items-center gap-0.5 text-amber-500">
                                @foreach (range(1, 5) as $star)
                                    <flux:icon.star :variant="$comment['rating'] >= $star ? 'solid' : 'outline'" class="size-3.5" />
                                @endforeach
                            </div>

                            <flux:text size="sm" class="whitespace-pre-line">{{ $comment['comment'] }}</flux:text>

                            <flux:text size="sm" class="text-zinc-500">{{ $comment['created_at'] }}</flux:text>
                        </div>
                    @empty
                        <flux:callout variant="secondary" icon="chat-bubble-left-right">
                            <flux:callout.text>{{ __('Ratings were submitted without written comments.') }}</flux:callout.text>
                        </flux:callout>
                    @endforelse
                </div>
            </div>
        @endif
    </section>
</div>
