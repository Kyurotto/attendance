<?php

use App\Models\AcademicYear;
use App\Models\Registration;
use App\Models\Student;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Student Attendance')] #[Layout('layouts.app')] class extends Component
{
    use WithPagination;

    public Student $student;

    #[Url(as: 'q')]
    public string $search = '';

    #[Url(as: 'attendance')]
    public string $attendanceState = '';

    #[Url(as: 'from')]
    public string $dateFrom = '';

    #[Url(as: 'to')]
    public string $dateTo = '';

    #[Url(as: 'year')]
    public string $academicYearFilter = '';

    /**
     * The academic years offered in the filter.
     *
     * @return \Illuminate\Support\Collection<int, AcademicYear>
     */
    #[Computed]
    public function academicYears(): \Illuminate\Support\Collection
    {
        return AcademicYear::query()->orderByDesc('name')->get();
    }

    public function mount(Student $student): void
    {
        $this->student = $student->load(['user', 'division', 'programRelation', 'sectionRelation', 'academicYear', 'department']);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
        unset($this->registrations, $this->summary);
    }

    public function updatedAttendanceState(): void
    {
        $this->resetPage();
        unset($this->registrations, $this->summary);
    }

    public function updatedDateFrom(): void
    {
        $this->resetPage();
        unset($this->registrations, $this->summary);
    }

    public function updatedDateTo(): void
    {
        $this->resetPage();
        unset($this->registrations, $this->summary);
    }

    public function updatedAcademicYearFilter(): void
    {
        $this->resetPage();
        unset($this->registrations, $this->summary);
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->attendanceState = '';
        $this->dateFrom = '';
        $this->dateTo = '';
        $this->academicYearFilter = '';
        $this->resetPage();
        unset($this->registrations, $this->summary);
    }

    /**
     * @return array{total: int, timed_in: int, timed_out: int}
     */
    #[Computed]
    public function summary(): array
    {
        $query = $this->baseQuery();

        return [
            'total' => (clone $query)->count(),
            'timed_in' => (clone $query)->whereNotNull('checked_in_at')->count(),
            'timed_out' => (clone $query)->whereNotNull('checked_out_at')->count(),
        ];
    }

    #[Computed]
    public function registrations(): LengthAwarePaginator
    {
        return $this->baseQuery()
            ->with(['event', 'attendanceEntries', 'sessionAttendance.session'])
            ->orderByDesc('registered_at')
            ->paginate(10);
    }

    private function baseQuery()
    {
        $search = trim($this->search);

        return Registration::query()
            ->where('user_id', $this->student->user_id)
            ->whereHas('event', fn ($query) => $query
                ->when($search !== '', fn ($eventQuery) => $eventQuery->where('title', 'like', '%'.$search.'%')))
            ->when($this->attendanceState === 'timed_in', fn ($query) => $query->whereNotNull('checked_in_at')->whereNull('checked_out_at'))
            ->when($this->attendanceState === 'timed_out', fn ($query) => $query->whereNotNull('checked_out_at'))
            ->when($this->attendanceState === 'not_timed_in', fn ($query) => $query->whereNull('checked_in_at'))
            ->when($this->dateFrom !== '', fn ($query) => $query->whereDate('registered_at', '>=', $this->dateFrom))
            ->when($this->dateTo !== '', fn ($query) => $query->whereDate('registered_at', '<=', $this->dateTo))
            ->when($this->academicYearFilter !== '', fn ($query) => $query->whereHas('event', fn ($eventQuery) => $eventQuery->where('academic_year_id', (int) $this->academicYearFilter)));
    }
}; ?>

<div class="flex w-full flex-1 flex-col gap-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:button size="sm" variant="ghost" icon="arrow-left" :href="route('admin.students.index')" wire:navigate>
                {{ __('Back to students') }}
            </flux:button>
            <flux:heading level="1" class="mt-2">{{ __('Student Attendance History') }}</flux:heading>
            <flux:subheading>
                {{ $student->user?->name }} · {{ $student->student_no }}
            </flux:subheading>
        </div>

        <div class="flex flex-wrap gap-2">
            <flux:button variant="outline" icon="arrow-down-tray" :href="route('admin.students.attendance.export', ['student' => $student, 'from' => $dateFrom ?: null, 'to' => $dateTo ?: null, 'q' => $search ?: null, 'attendance' => $attendanceState ?: null, 'year' => $academicYearFilter ?: null])">
                {{ __('Export CSV') }}
            </flux:button>
            <flux:button variant="outline" icon="qr-code" :href="route('admin.students.qr', $student)" wire:navigate>
                {{ __('QR ID') }}
            </flux:button>
        </div>
    </div>

    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:text size="sm">{{ __('Division') }}</flux:text>
            <div class="mt-1 font-medium">{{ $student->division?->name ?? $student->department?->name ?? '—' }}</div>
        </div>
        <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:text size="sm">{{ __('Program / Strand') }}</flux:text>
            <div class="mt-1 font-medium">{{ $student->programRelation?->name ?? $student->program ?? '—' }}</div>
        </div>
        <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:text size="sm">{{ __('Section') }}</flux:text>
            <div class="mt-1 font-medium">{{ $student->sectionRelation?->name ?? $student->section ?? '—' }}</div>
        </div>
        <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:text size="sm">{{ __('Academic Year') }}</flux:text>
            <div class="mt-1 font-medium">{{ $student->academicYear?->name ?? '—' }}</div>
        </div>
    </div>

    <div class="grid gap-4 sm:grid-cols-3">
        <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:text size="sm">{{ __('Total records') }}</flux:text>
            <div class="mt-1 text-2xl font-semibold">{{ $this->summary['total'] }}</div>
        </div>
        <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:text size="sm">{{ __('Timed in') }}</flux:text>
            <div class="mt-1 text-2xl font-semibold">{{ $this->summary['timed_in'] }}</div>
        </div>
        <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:text size="sm">{{ __('Timed out') }}</flux:text>
            <div class="mt-1 text-2xl font-semibold">{{ $this->summary['timed_out'] }}</div>
        </div>
    </div>

    <div class="flex flex-wrap items-end gap-3">
        <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :label="__('Search event')" :placeholder="__('Event name')" class="w-full sm:w-64" />
        <flux:select wire:model.live="attendanceState" :label="__('Attendance')" class="w-full sm:w-48">
            <flux:select.option value="">{{ __('All records') }}</flux:select.option>
            <flux:select.option value="timed_in">{{ __('Timed in only') }}</flux:select.option>
            <flux:select.option value="timed_out">{{ __('Timed out') }}</flux:select.option>
            <flux:select.option value="not_timed_in">{{ __('Not timed in') }}</flux:select.option>
        </flux:select>
        <flux:input type="date" wire:model.live="dateFrom" :label="__('From')" class="w-full sm:w-44" />
        <flux:input type="date" wire:model.live="dateTo" :label="__('To')" class="w-full sm:w-44" />
        <flux:select wire:model.live="academicYearFilter" :label="__('Academic year')" class="w-full sm:w-48">
            <flux:select.option value="">{{ __('All academic years') }}</flux:select.option>
            @foreach ($this->academicYears as $academicYear)
                <flux:select.option :value="$academicYear->id">{{ $academicYear->label() }}</flux:select.option>
            @endforeach
        </flux:select>
        @if ($search !== '' || $attendanceState !== '' || $dateFrom !== '' || $dateTo !== '' || $academicYearFilter !== '')
            <flux:button variant="ghost" wire:click="clearFilters">
                {{ __('Clear filters') }}
            </flux:button>
        @endif
    </div>

    <div class="space-y-4">
        @forelse ($this->registrations as $registration)
            @php
                $sessions = $registration->sessionAttendance->sortBy(fn ($a) => $a->session?->starts_at);
            @endphp
            <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700 sm:p-5">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <flux:heading level="2" size="sm">{{ $registration->event->title }}</flux:heading>
                        <flux:text size="sm">{{ $registration->event->starts_at?->format('D, M j, Y g:i A') }}</flux:text>
                    </div>
                    <flux:badge :color="$registration->status->color()" size="sm">{{ $registration->status->label() }}</flux:badge>
                </div>

                @php
                    $dayEntries = $registration->attendanceEntries->keyBy('period');
                    $windowCells = [
                        ['morning', 'in', __('Morning in')],
                        ['morning', 'out', __('Morning out')],
                        ['afternoon', 'in', __('Afternoon in')],
                        ['afternoon', 'out', __('Afternoon out')],
                    ];
                @endphp

                <div class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    @foreach ($windowCells as [$period, $windowType, $label])
                        @php
                            $entry = $dayEntries->get($period);
                            $moment = $windowType === 'in' ? $entry?->timed_in_at : $entry?->timed_out_at;
                            $isEarly = $windowType === 'in' ? $entry?->isEarly() : $entry?->isEarlyTimeOut();
                            $isLate = $windowType === 'in' ? $entry?->isLate() : $entry?->isLateTimeOut();
                        @endphp
                        <div class="rounded-lg bg-zinc-50 p-3 dark:bg-zinc-800/60">
                            <flux:text size="sm">{{ $label }}</flux:text>
                            <div class="mt-1 flex items-center gap-1.5 font-medium">
                                {{ $moment?->format('g:i A') ?? '—' }}

                                @if ($isEarly)
                                    <flux:badge color="blue" size="sm">{{ __('Early') }}</flux:badge>
                                @elseif ($isLate)
                                    <flux:badge color="amber" size="sm">{{ __('Late') }}</flux:badge>
                                @endif
                            </div>
                        </div>
                    @endforeach
                    <div class="rounded-lg bg-zinc-50 p-3 dark:bg-zinc-800/60">
                        <flux:text size="sm">{{ __('Method') }}</flux:text>
                        <div class="mt-1 font-medium">{{ $registration->check_in_method ? strtoupper($registration->check_in_method) : '—' }}</div>
                    </div>
                    <div class="rounded-lg bg-zinc-50 p-3 dark:bg-zinc-800/60">
                        <flux:text size="sm">{{ __('Registered at') }}</flux:text>
                        <div class="mt-1 font-medium">{{ $registration->registered_at?->format('M j, Y g:i A') ?? '—' }}</div>
                    </div>
                </div>

                @if ($sessions->isNotEmpty())
                    <div class="mt-4 overflow-x-auto">
                        <flux:table>
                            <flux:table.columns>
                                <flux:table.column>{{ __('Session') }}</flux:table.column>
                                <flux:table.column>{{ __('Time in') }}</flux:table.column>
                                <flux:table.column>{{ __('Time out') }}</flux:table.column>
                            </flux:table.columns>
                            <flux:table.rows>
                                @foreach ($sessions as $attendance)
                                    <flux:table.row :key="$attendance->id">
                                        <flux:table.cell>{{ $attendance->session?->title ?? __('Session') }}</flux:table.cell>
                                        <flux:table.cell>{{ $attendance->checked_in_at?->format('M j, g:i A') ?? '—' }}</flux:table.cell>
                                        <flux:table.cell>{{ $attendance->checked_out_at?->format('M j, g:i A') ?? '—' }}</flux:table.cell>
                                    </flux:table.row>
                                @endforeach
                            </flux:table.rows>
                        </flux:table>
                    </div>
                @endif
            </div>
        @empty
            <div class="rounded-xl border border-zinc-200 p-6 text-center dark:border-zinc-700">
                <flux:text>{{ __('No attendance records yet.') }}</flux:text>
            </div>
        @endforelse
    </div>

    <div>
        {{ $this->registrations->links() }}
    </div>
</div>
