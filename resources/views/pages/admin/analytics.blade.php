<?php

use App\Models\AcademicYear;
use App\Support\AnalyticsReport;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('Analytics')] class extends Component {
    #[Url(as: 'period')]
    public string $period = AnalyticsReport::DEFAULT_PERIOD;

    #[Url(as: 'year')]
    public string $academicYearFilter = '';

    public function mount(): void
    {
        abort_unless(Auth::user()->isAdmin(), 403);
    }

    /**
     * @return array<string, mixed>
     */
    #[Computed]
    public function report(): array
    {
        return AnalyticsReport::forPeriod($this->period, $this->academicYearId())->summary();
    }

    /**
     * The academic years offered in the filter.
     *
     * @return Collection<int, AcademicYear>
     */
    #[Computed]
    public function academicYears(): Collection
    {
        return AcademicYear::query()->orderByDesc('name')->get();
    }

    public function updatedPeriod(): void
    {
        unset($this->report);
    }

    public function updatedAcademicYearFilter(): void
    {
        unset($this->report);
    }

    private function academicYearId(): ?int
    {
        return $this->academicYearFilter !== '' ? (int) $this->academicYearFilter : null;
    }
}; ?>

<div class="flex w-full flex-1 flex-col gap-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div class="space-y-1">
            <flux:heading level="1">{{ __('Analytics') }}</flux:heading>
            <flux:subheading>{{ __('Attendance and feedback across every finished event.') }}</flux:subheading>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <flux:select wire:model.live="period" class="w-44" :aria-label="__('Period')">
                <flux:select.option value="all">{{ __('All time') }}</flux:select.option>
                <flux:select.option value="365">{{ __('Last 12 months') }}</flux:select.option>
                <flux:select.option value="90">{{ __('Last 90 days') }}</flux:select.option>
                <flux:select.option value="30">{{ __('Last 30 days') }}</flux:select.option>
            </flux:select>

            <flux:select wire:model.live="academicYearFilter" class="w-44" :aria-label="__('Academic year')">
                <flux:select.option value="">{{ __('All academic years') }}</flux:select.option>
                @foreach ($this->academicYears as $academicYear)
                    <flux:select.option :value="$academicYear->id">{{ $academicYear->label() }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:button
                variant="primary"
                icon="arrow-down-tray"
                :href="route('admin.analytics.export', ['period' => $period, 'academic_year' => $academicYearFilter ?: null])"
            >
                {{ __('Export CSV') }}
            </flux:button>
        </div>
    </div>

    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6">
        <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:text size="sm">{{ __('Events held') }}</flux:text>
            <div class="mt-1 text-2xl font-semibold tabular-nums">{{ $this->report['totals']['events'] }}</div>
        </div>

        <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:text size="sm">{{ __('Registrations') }}</flux:text>
            <div class="mt-1 text-2xl font-semibold tabular-nums">{{ $this->report['totals']['registered'] }}</div>
        </div>

        <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:text size="sm">{{ __('Checked in') }}</flux:text>
            <div class="mt-1 text-2xl font-semibold tabular-nums">{{ $this->report['totals']['checked_in'] }}</div>
        </div>

        <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:text size="sm">{{ __('Timed out') }}</flux:text>
            <div class="mt-1 text-2xl font-semibold tabular-nums">{{ $this->report['totals']['timed_out'] }}</div>
            <flux:text size="sm">{{ $this->report['totals']['timeout_rate'] }}% {{ __('of checked-in') }}</flux:text>
        </div>

        <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:text size="sm">{{ __('Attendance rate') }}</flux:text>
            <div class="mt-1 text-2xl font-semibold tabular-nums">{{ $this->report['totals']['attendance_rate'] }}%</div>
        </div>

        <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:text size="sm">{{ __('Average rating') }}</flux:text>
            <div class="mt-1 flex items-center gap-2">
                @if ($this->report['totals']['feedback_average'] !== null)
                    <span class="text-2xl font-semibold tabular-nums">
                        {{ number_format($this->report['totals']['feedback_average'], 1) }}
                    </span>
                    <flux:icon.star variant="solid" class="size-4 text-amber-500" />
                    <flux:text size="sm" class="text-zinc-500">
                        {{ __(':count responses', ['count' => $this->report['totals']['feedback_count']]) }}
                    </flux:text>
                @else
                    <span class="text-2xl font-semibold">—</span>
                @endif
            </div>
        </div>
    </div>

    <section class="space-y-4">
        <div>
            <flux:heading level="2">{{ __('Event performance') }}</flux:heading>
            <flux:subheading>{{ __('Finished events in the selected period, newest first.') }}</flux:subheading>
        </div>

        <flux:table>
            <flux:table.columns>
                <flux:table.column>{{ __('Event') }}</flux:table.column>
                <flux:table.column>{{ __('Date') }}</flux:table.column>
                <flux:table.column>{{ __('Registered') }}</flux:table.column>
                <flux:table.column>{{ __('Checked in') }}</flux:table.column>
                <flux:table.column>{{ __('Attendance') }}</flux:table.column>
                <flux:table.column>{{ __('Capacity filled') }}</flux:table.column>
                <flux:table.column>{{ __('Rating') }}</flux:table.column>
                <flux:table.column />
            </flux:table.columns>

            <flux:table.rows>
                @forelse ($this->report['events'] as $row)
                    <flux:table.row :key="$row['id']">
                        <flux:table.cell>
                            <div class="grid gap-0.5">
                                <span class="font-medium">{{ $row['title'] }}</span>
                                <flux:text size="sm" class="text-zinc-500">{{ $row['organizer'] }}</flux:text>
                            </div>
                        </flux:table.cell>

                        <flux:table.cell>{{ $row['starts_at']->format('M j, Y') }}</flux:table.cell>
                        <flux:table.cell class="tabular-nums">{{ $row['registered'] }}</flux:table.cell>
                        <flux:table.cell class="tabular-nums">{{ $row['checked_in'] }}</flux:table.cell>
                        <flux:table.cell class="tabular-nums">{{ $row['attendance_rate'] }}%</flux:table.cell>
                        <flux:table.cell class="tabular-nums">
                            @if ($row['fill_rate'] !== null)
                                {{ $row['fill_rate'] }}%
                            @else
                                —
                            @endif
                        </flux:table.cell>

                        <flux:table.cell>
                            @if ($row['feedback_average'] !== null)
                                <span class="inline-flex items-center gap-1 tabular-nums">
                                    <flux:icon.star variant="solid" class="size-3.5 text-amber-500" />
                                    {{ number_format($row['feedback_average'], 1) }}
                                    <flux:text size="sm" class="text-zinc-500">({{ $row['feedback_count'] }})</flux:text>
                                </span>
                            @else
                                <flux:text size="sm" class="text-zinc-500">—</flux:text>
                            @endif
                        </flux:table.cell>

                        <flux:table.cell class="text-end">
                            <flux:button
                                size="sm"
                                variant="ghost"
                                icon="chart-bar"
                                :href="route('events.insights', $row['id'])"
                                :aria-label="__('Open insights for :event', ['event' => $row['title']])"
                                wire:navigate
                            />
                        </flux:table.cell>
                    </flux:table.row>
                @empty
                    <flux:table.row>
                        <flux:table.cell colspan="8">
                            <flux:text>
                                {{ __('No events have finished in this period yet. Analytics appears once an event has ended.') }}
                            </flux:text>
                        </flux:table.cell>
                    </flux:table.row>
                @endforelse
            </flux:table.rows>
        </flux:table>
    </section>

    <div class="grid gap-6 lg:grid-cols-2">
        <section class="space-y-4">
            <div>
                <flux:heading level="2">{{ __('Attendance trend') }}</flux:heading>
                <flux:subheading>{{ __('Check-in rate per month across finished events.') }}</flux:subheading>
            </div>

            <div class="space-y-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                @forelse ($this->report['monthly'] as $row)
                    <div class="flex items-center gap-3" :key="$row['label']">
                        <flux:text size="sm" class="w-20 shrink-0">{{ $row['label'] }}</flux:text>

                        <div class="h-3 flex-1 overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-800">
                            <div
                                class="h-full rounded-full bg-blue-600 dark:bg-blue-500"
                                style="width: {{ max($row['rate'], 2) }}%"
                            ></div>
                        </div>

                        <flux:text size="sm" class="w-10 shrink-0 text-end tabular-nums">{{ $row['rate'] }}%</flux:text>
                        <flux:text size="sm" class="w-16 shrink-0 text-end text-zinc-500">
                            {{ trans_choice(':count event|:count events', $row['events']) }}
                        </flux:text>
                    </div>
                @empty
                    <flux:callout variant="secondary" icon="information-circle">
                        <flux:callout.text>{{ __('No attendance data for this period yet.') }}</flux:callout.text>
                    </flux:callout>
                @endforelse
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                    <flux:text size="sm">{{ __('Waitlisted') }}</flux:text>
                    <div class="mt-1 text-xl font-semibold tabular-nums">{{ $this->report['totals']['waitlisted'] }}</div>
                </div>

                <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                    <flux:text size="sm">{{ __('Cancelled') }}</flux:text>
                    <div class="mt-1 text-xl font-semibold tabular-nums">{{ $this->report['totals']['cancelled'] }}</div>
                </div>
            </div>
        </section>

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
                            <flux:table.cell class="tabular-nums">{{ $row['total'] }}</flux:table.cell>
                            <flux:table.cell class="tabular-nums">{{ $row['checked_in'] }}</flux:table.cell>
                            <flux:table.cell class="tabular-nums">{{ $row['rate'] }}%</flux:table.cell>
                        </flux:table.row>
                    @empty
                        <flux:table.row>
                            <flux:table.cell colspan="4">
                                <flux:text>{{ __('No registrations recorded for this period yet.') }}</flux:text>
                            </flux:table.cell>
                        </flux:table.row>
                    @endforelse
                </flux:table.rows>
            </flux:table>
        </section>
    </div>

    <section class="space-y-4">
        <div>
            <flux:heading level="2">{{ __('Upcoming load') }}</flux:heading>
            <flux:subheading>{{ __('Published events that have not started yet.') }}</flux:subheading>
        </div>

        <div class="space-y-3">
            @forelse ($this->report['upcoming'] as $row)
                <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700" :key="$row['id']">
                    <div class="flex flex-wrap items-end justify-between gap-2">
                        <div>
                            <div class="font-medium">{{ $row['title'] }}</div>
                            <flux:text size="sm" class="text-zinc-500">
                                {{ $row['starts_at']->format('l, M j, Y g:i A') }}
                            </flux:text>
                        </div>

                        <flux:text size="sm" class="tabular-nums text-zinc-500">
                            @if ($row['capacity'] !== null)
                                {{ __(':registered of :capacity registered', ['registered' => $row['registered'], 'capacity' => $row['capacity']]) }}
                            @else
                                {{ __(':registered registered', ['registered' => $row['registered']]) }}
                            @endif
                        </flux:text>
                    </div>

                    @if ($row['fill_rate'] !== null)
                        <div class="mt-3 h-2 overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-800">
                            <div
                                class="h-full rounded-full bg-blue-600 dark:bg-blue-500"
                                style="width: {{ max($row['fill_rate'], 2) }}%"
                            ></div>
                        </div>
                    @endif
                </div>
            @empty
                <flux:callout variant="secondary" icon="calendar-days">
                    <flux:callout.text>{{ __('No published events are scheduled yet.') }}</flux:callout.text>
                </flux:callout>
            @endforelse
        </div>
    </section>
</div>
