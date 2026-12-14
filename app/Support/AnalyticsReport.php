<?php

namespace App\Support;

use App\Enums\EventStatus;
use App\Enums\RegistrationStatus;
use App\Models\Event;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Cross-event attendance and feedback aggregates for the admin dashboard.
 *
 * Every section is built from a fixed number of set-based queries (events,
 * registrations, feedback) rather than per-event lookups, so the dashboard
 * stays cheap as the number of events grows.
 *
 * @phpstan-type EventRow array{
 *     id: int,
 *     title: string,
 *     slug: string,
 *     academic_year: string|null,
 *     organizer: string,
 *     starts_at: Carbon,
 *     status: EventStatus,
 *     registered: int,
 *     checked_in: int,
 *     waitlisted: int,
 *     cancelled: int,
 *     attendance_rate: int,
 *     capacity: int|null,
 *     fill_rate: int|null,
 *     feedback_count: int,
 *     feedback_average: float|null
 * }
 * @phpstan-type TotalsRow array{
 *     events: int,
 *     registered: int,
 *     checked_in: int,
 *     waitlisted: int,
 *     cancelled: int,
 *     attendance_rate: int,
 *     feedback_count: int,
 *     feedback_average: float|null
 * }
 * @phpstan-type MonthRow array{label: string, events: int, rate: int}
 * @phpstan-type DepartmentRow array{code: string, total: int, checked_in: int, rate: int}
 * @phpstan-type UpcomingRow array{
 *     id: int,
 *     title: string,
 *     slug: string,
 *     starts_at: Carbon,
 *     registered: int,
 *     capacity: int|null,
 *     fill_rate: int|null
 * }
 */
final class AnalyticsReport
{
    /**
     * The period value used when none (or an unknown one) is supplied.
     */
    public const DEFAULT_PERIOD = 'all';

    /**
     * Supported period filters, mapped to the number of days they cover.
     *
     * @var array<int, int>
     */
    public const PERIODS = [
        30 => 30,
        90 => 90,
        365 => 365,
    ];

    /**
     * @var Collection<int, Event>|null
     */
    private ?Collection $completed = null;

    private function __construct(
        private readonly ?Carbon $from,
        private readonly string $period,
        private readonly ?int $academicYearId = null,
    ) {}

    /**
     * Build a report for one of the values in PERIODS, or all time,
     * optionally limited to a single academic year.
     */
    public static function forPeriod(string $period, ?int $academicYearId = null): self
    {
        $days = is_numeric($period) ? (self::PERIODS[(int) $period] ?? null) : null;
        $key = $days === null ? self::DEFAULT_PERIOD : (string) $days;

        return new self(
            $days === null ? null : Carbon::now()->subDays($days)->startOfDay(),
            $key,
            $academicYearId,
        );
    }

    /**
     * The normalized period value, safe to use in filenames and URLs.
     */
    public function periodKey(): string
    {
        return $this->period;
    }

    /**
     * One row per event that has already finished, newest first.
     *
     * @return array<int, EventRow>
     */
    public function events(): array
    {
        $events = $this->completedEvents();

        if ($events->isEmpty()) {
            return [];
        }

        $counts = $this->registrationCounts($events);
        $feedback = $this->feedbackTotals($events);
        $timedOut = $this->timedOutCounts($events);

        return $events
            ->map(function (Event $event) use ($counts, $feedback, $timedOut): array {
                $registered = $counts[$event->id][RegistrationStatus::Registered->value] ?? 0;
                $checkedIn = $counts[$event->id][RegistrationStatus::CheckedIn->value] ?? 0;
                $active = $registered + $checkedIn;
                $capacity = $event->max_participants;
                $rating = $feedback[$event->id] ?? null;

                return [
                    'id' => $event->id,
                    'title' => $event->title,
                    'slug' => $event->slug,
                    'academic_year' => $event->academicYear?->label(),
                    'organizer' => $event->organizer->name,
                    'starts_at' => $event->starts_at,
                    'status' => $event->status,
                    'registered' => $active,
                    'checked_in' => $checkedIn,
                    'timed_out' => $timedOut[$event->id] ?? 0,
                    'waitlisted' => $counts[$event->id][RegistrationStatus::Waitlisted->value] ?? 0,
                    'cancelled' => $counts[$event->id][RegistrationStatus::Cancelled->value] ?? 0,
                    'attendance_rate' => $active > 0 ? (int) round($checkedIn / $active * 100) : 0,
                    'capacity' => $capacity,
                    'fill_rate' => $this->percentage($active, $capacity),
                    'feedback_count' => $rating['total'] ?? 0,
                    'feedback_average' => $rating['average'] ?? null,
                ];
            })
            ->all();
    }

    /**
     * The data rendered on the analytics page.
     *
     * @return array{
     *     events: array<int, EventRow>,
     *     totals: TotalsRow,
     *     monthly: array<int, MonthRow>,
     *     departments: array<int, DepartmentRow>,
     *     upcoming: array<int, UpcomingRow>
     * }
     */
    public function summary(): array
    {
        $events = $this->events();
        $registered = array_sum(array_column($events, 'registered'));
        $checkedIn = array_sum(array_column($events, 'checked_in'));

        $timedOut = array_sum(array_column($events, 'timed_out'));

        return [
            'events' => $events,
            'totals' => [
                'events' => count($events),
                'registered' => $registered,
                'checked_in' => $checkedIn,
                'timed_out' => $timedOut,
                'waitlisted' => array_sum(array_column($events, 'waitlisted')),
                'cancelled' => array_sum(array_column($events, 'cancelled')),
                'attendance_rate' => $registered > 0 ? (int) round($checkedIn / $registered * 100) : 0,
                'timeout_rate' => $checkedIn > 0 ? (int) round($timedOut / $checkedIn * 100) : 0,
                'feedback_count' => array_sum(array_column($events, 'feedback_count')),
                'feedback_average' => $this->weightedAverage($events),
            ],
            'monthly' => $this->monthlyTrend($events),
            'departments' => $this->departments($this->eventIds($this->completedEvents())),
            'upcoming' => $this->upcoming(),
        ];
    }

    /**
     * The primary keys of the given events.
     *
     * @param  Collection<int, Event>  $events
     * @return array<int, int>
     */
    private function eventIds(Collection $events): array
    {
        return $events->map(fn (Event $event): int => $event->id)->all();
    }

    /**
     * The finished events inside the selected period.
     *
     * @return Collection<int, Event>
     */
    private function completedEvents(): Collection
    {
        if ($this->completed !== null) {
            return $this->completed;
        }

        $events = Event::query()
            ->whereIn('status', [EventStatus::Published->value, EventStatus::Archived->value])
            ->when($this->from !== null, fn (Builder $query) => $query->where('starts_at', '>=', $this->from))
            ->when($this->academicYearId !== null, fn (Builder $query) => $query->where('academic_year_id', $this->academicYearId))
            ->with(['organizer:id,name', 'academicYear:id,name,semester'])
            ->orderByDesc('starts_at')
            ->get();

        return $this->completed = $events
            ->filter(fn (Event $event): bool => $event->hasEnded())
            ->values();
    }

    /**
     * Registration counts grouped by event and status.
     *
     * @param  Collection<int, Event>  $events
     * @return array<int, array<string, int>>
     */
    private function registrationCounts(Collection $events): array
    {
        $rows = DB::table('registrations')
            ->select('event_id', 'status')
            ->selectRaw('count(*) as total')
            ->whereIn('event_id', $this->eventIds($events))
            ->groupBy('event_id', 'status')
            ->get();

        $counts = [];

        foreach ($rows as $row) {
            $counts[(int) $row->event_id][(string) $row->status] = (int) $row->total;
        }

        return $counts;
    }

    /**
     * Timed-out counts grouped by event.
     *
     * @param  Collection<int, Event>  $events
     * @return array<int, int>
     */
    private function timedOutCounts(Collection $events): array
    {
        $rows = DB::table('registrations')
            ->select('event_id')
            ->selectRaw('count(*) as total')
            ->whereIn('event_id', $this->eventIds($events))
            ->whereNotNull('checked_out_at')
            ->groupBy('event_id')
            ->get();

        $counts = [];

        foreach ($rows as $row) {
            $counts[(int) $row->event_id] = (int) $row->total;
        }

        return $counts;
    }

    /**
     * Feedback response totals and averages grouped by event.
     *
     * @param  Collection<int, Event>  $events
     * @return array<int, array{total: int, average: float}>
     */
    private function feedbackTotals(Collection $events): array
    {
        $rows = DB::table('event_feedback')
            ->join('registrations', 'registrations.id', '=', 'event_feedback.registration_id')
            ->select('registrations.event_id')
            ->selectRaw('count(*) as total, avg(event_feedback.rating) as average')
            ->whereIn('registrations.event_id', $this->eventIds($events))
            ->groupBy('registrations.event_id')
            ->get();

        $feedback = [];

        foreach ($rows as $row) {
            $feedback[(int) $row->event_id] = [
                'total' => (int) $row->total,
                'average' => round((float) $row->average, 1),
            ];
        }

        return $feedback;
    }

    /**
     * Response-weighted average rating across every event in the report.
     *
     * @param  array<int, EventRow>  $events
     */
    private function weightedAverage(array $events): ?float
    {
        $rated = array_filter($events, fn (array $row): bool => $row['feedback_count'] > 0);

        if ($rated === []) {
            return null;
        }

        $responses = array_sum(array_column($rated, 'feedback_count'));
        $sum = array_sum(array_map(
            fn (array $row): float => (float) $row['feedback_average'] * $row['feedback_count'],
            $rated,
        ));

        return round($sum / max($responses, 1), 1);
    }

    /**
     * Attendance rate per calendar month, oldest first, capped to the last year.
     *
     * @param  array<int, EventRow>  $events
     * @return array<int, MonthRow>
     */
    private function monthlyTrend(array $events): array
    {
        $months = [];

        foreach ($events as $row) {
            $key = $row['starts_at']->format('Y-m');

            $months[$key] ??= [
                'date' => $row['starts_at'],
                'events' => 0,
                'registered' => 0,
                'checked_in' => 0,
            ];

            $months[$key]['events']++;
            $months[$key]['registered'] += $row['registered'];
            $months[$key]['checked_in'] += $row['checked_in'];
        }

        ksort($months);

        $trend = [];

        foreach (array_slice($months, -12, null, true) as $month) {
            $trend[] = [
                'label' => $month['date']->format('M Y'),
                'events' => $month['events'],
                'rate' => $month['registered'] > 0 ? (int) round($month['checked_in'] / $month['registered'] * 100) : 0,
            ];
        }

        return $trend;
    }

    /**
     * Attendance by department across every completed event in the report.
     *
     * @param  array<int, int>  $eventIds
     * @return array<int, DepartmentRow>
     */
    private function departments(array $eventIds): array
    {
        if ($eventIds === []) {
            return [];
        }

        $rows = DB::table('registrations')
            ->join('users', 'users.id', '=', 'registrations.user_id')
            ->leftJoin('students', 'students.user_id', '=', 'users.id')
            ->leftJoin('departments', 'departments.id', '=', 'students.department_id')
            ->whereIn('registrations.event_id', $eventIds)
            ->whereIn('registrations.status', [
                RegistrationStatus::Registered->value,
                RegistrationStatus::CheckedIn->value,
            ])
            ->select('departments.code')
            ->selectRaw(
                'count(*) as total, sum(case when registrations.status = ? then 1 else 0 end) as checked_in',
                [RegistrationStatus::CheckedIn->value],
            )
            ->groupBy('departments.code')
            ->get();

        $departments = [];

        foreach ($rows as $row) {
            $total = (int) $row->total;
            $checkedIn = (int) $row->checked_in;

            $departments[] = [
                'code' => $row->code === null ? 'Unassigned' : (string) $row->code,
                'total' => $total,
                'checked_in' => $checkedIn,
                'rate' => $total > 0 ? (int) round($checkedIn / $total * 100) : 0,
            ];
        }

        usort($departments, fn (array $left, array $right): int => $right['total'] <=> $left['total']);

        return $departments;
    }

    /**
     * The next published events and how full they already are.
     *
     * @return array<int, UpcomingRow>
     */
    private function upcoming(): array
    {
        $events = Event::query()
            ->published()
            ->when($this->academicYearId !== null, fn (Builder $query) => $query->where('academic_year_id', $this->academicYearId))
            ->where('starts_at', '>', Carbon::now())
            ->orderBy('starts_at')
            ->limit(6)
            ->get();

        if ($events->isEmpty()) {
            return [];
        }

        $counts = $this->registrationCounts($events);

        return $events
            ->map(function (Event $event) use ($counts): array {
                $registered = ($counts[$event->id][RegistrationStatus::Registered->value] ?? 0)
                    + ($counts[$event->id][RegistrationStatus::CheckedIn->value] ?? 0);

                return [
                    'id' => $event->id,
                    'title' => $event->title,
                    'slug' => $event->slug,
                    'starts_at' => $event->starts_at,
                    'registered' => $registered,
                    'capacity' => $event->max_participants,
                    'fill_rate' => $this->percentage($registered, $event->max_participants),
                ];
            })
            ->all();
    }

    /**
     * Convert a count and a capacity into a whole percentage, clamped to 100.
     */
    private function percentage(int $value, ?int $capacity): ?int
    {
        if ($capacity === null) {
            return null;
        }

        return min(100, (int) round($value / max($capacity, 1) * 100));
    }
}
