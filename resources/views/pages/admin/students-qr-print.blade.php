<?php

use App\Models\AcademicYear;
use App\Models\Division;
use App\Models\Program;
use App\Models\Section;
use App\Models\Student;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('Print Student QR IDs')] #[Layout('layouts.app')] class extends Component {
    #[Url]
    public string $search = '';

    #[Url]
    public ?int $division_id = null;

    #[Url]
    public ?int $program_id = null;

    #[Url]
    public ?int $section_id = null;

    #[Url]
    public ?int $academic_year_id = null;

    public function updatedDivisionId(): void
    {
        $this->program_id = null;
        $this->section_id = null;
        unset($this->programs, $this->sections, $this->students);
    }

    public function updatedProgramId(): void
    {
        $this->section_id = null;
        unset($this->sections, $this->students);
    }

    #[Computed]
    public function divisions(): Collection
    {
        return Division::query()->orderBy('name')->get();
    }

    #[Computed]
    public function programs(): Collection
    {
        if (! $this->division_id) {
            return collect();
        }

        return Program::query()->where('division_id', $this->division_id)->orderBy('name')->get();
    }

    #[Computed]
    public function sections(): Collection
    {
        $query = Section::query()->orderBy('name');

        if ($this->program_id) {
            $query->where('program_id', $this->program_id);
        } elseif ($this->division_id) {
            $query->whereHas('program', fn ($q) => $q->where('division_id', $this->division_id));
        } else {
            return collect();
        }

        return $query->get();
    }

    #[Computed]
    public function academicYears(): Collection
    {
        return AcademicYear::query()->orderByDesc('name')->get();
    }

    #[Computed]
    public function students(): Collection
    {
        return Student::query()
            ->with(['user', 'division', 'programRelation', 'sectionRelation', 'academicYear', 'department'])
            ->when($this->search !== '', function ($q): void {
                $term = '%'.$this->search.'%';
                $q->where(function ($q) use ($term): void {
                    $q->where('student_no', 'like', $term)
                        ->orWhereHas('user', fn ($u) => $u->where('name', 'like', $term)->orWhere('email', 'like', $term));
                });
            })
            ->when($this->division_id, fn ($q) => $q->where('division_id', $this->division_id))
            ->when($this->program_id, fn ($q) => $q->where('program_id', $this->program_id))
            ->when($this->section_id, fn ($q) => $q->where('section_id', $this->section_id))
            ->when($this->academic_year_id, fn ($q) => $q->where('academic_year_id', $this->academic_year_id))
            ->orderBy('student_no')
            ->limit(200)
            ->get();
    }
}; ?>

<div class="flex w-full flex-1 flex-col gap-6">
    <div class="flex flex-wrap items-end justify-between gap-4 print:hidden">
        <div>
            <flux:button size="sm" variant="ghost" icon="arrow-left" :href="route('admin.students.index')" wire:navigate>
                {{ __('Back to students') }}
            </flux:button>
            <flux:heading level="1" class="mt-2">{{ __('Bulk Student QR IDs') }}</flux:heading>
            <flux:subheading>{{ __('Filter students then print QR ID cards (max 200 shown).') }}</flux:subheading>
        </div>
        <flux:button variant="primary" icon="printer" x-data x-on:click="window.print()">
            {{ __('Print') }}
        </flux:button>
    </div>

    <div class="grid gap-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700 md:grid-cols-2 xl:grid-cols-5 print:hidden">
        <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :label="__('Search')" placeholder="{{ __('Name / student no') }}" />
        <flux:select wire:model.live="division_id" :label="__('Division')">
            <flux:select.option value="">{{ __('All divisions') }}</flux:select.option>
            @foreach ($this->divisions as $division)
                <flux:select.option :value="$division->id">{{ $division->name }}</flux:select.option>
            @endforeach
        </flux:select>
        <flux:select wire:model.live="program_id" :label="__('Program / Strand')" :disabled="! $division_id">
            <flux:select.option value="">{{ __('All programs') }}</flux:select.option>
            @foreach ($this->programs as $program)
                <flux:select.option :value="$program->id">{{ $program->name }}</flux:select.option>
            @endforeach
        </flux:select>
        <flux:select wire:model.live="section_id" :label="__('Section')" :disabled="! $division_id">
            <flux:select.option value="">{{ __('All sections') }}</flux:select.option>
            @foreach ($this->sections as $section)
                <flux:select.option :value="$section->id">{{ $section->name }}</flux:select.option>
            @endforeach
        </flux:select>
        <flux:select wire:model.live="academic_year_id" :label="__('Academic Year')">
            <flux:select.option value="">{{ __('All AY') }}</flux:select.option>
            @foreach ($this->academicYears as $ay)
                <flux:select.option :value="$ay->id">{{ $ay->name }}</flux:select.option>
            @endforeach
        </flux:select>
    </div>

    <flux:text class="print:hidden">{{ __('Showing :count student(s).', ['count' => $this->students->count()]) }}</flux:text>

    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3 print:grid-cols-2 print:gap-3">
        @forelse ($this->students as $student)
            <div class="break-inside-avoid rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900 print:border-zinc-400">
                <div class="flex gap-4">
                    <div class="shrink-0 rounded-lg bg-white p-2">
                        {!! \App\Support\QrCode::svg((string) ($student->qr_token ?: $student->student_no), 120, 1) !!}
                    </div>
                    <div class="min-w-0 flex-1">
                        <div class="text-xs font-semibold uppercase tracking-wide text-zinc-500">{{ config('app.name') }}</div>
                        <div class="mt-1 truncate font-semibold">{{ $student->user?->name }}</div>
                        <div class="text-sm text-zinc-600 dark:text-zinc-300">{{ $student->student_no }}</div>
                        <div class="mt-2 space-y-1 text-xs text-zinc-600 dark:text-zinc-300">
                            <div>{{ $student->division?->name ?? '—' }}</div>
                            <div>{{ $student->programRelation?->name ?? $student->program ?? '—' }}</div>
                            <div>{{ $student->sectionRelation?->name ?? $student->section ?? '—' }} @if($student->sectionRelation?->year_level_label) · {{ $student->sectionRelation?->year_level_label }} @endif</div>
                        </div>
                    </div>
                </div>
            </div>
        @empty
            <div class="rounded-xl border border-zinc-200 p-6 text-center dark:border-zinc-700 sm:col-span-2 xl:col-span-3 print:hidden">
                <flux:text>{{ __('No students found for the selected filters.') }}</flux:text>
            </div>
        @endforelse
    </div>
</div>
