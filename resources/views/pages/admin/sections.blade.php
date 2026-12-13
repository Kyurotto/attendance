<?php

use App\Models\AcademicYear;
use App\Models\AuditLog;
use App\Models\Program;
use App\Models\Section;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Sections')] class extends Component {
    use WithPagination;

    public ?int $editingId = null;

    public ?int $program_id = null;

    public ?int $academic_year_id = null;

    public ?int $year_level = null;

    public string $name = '';

    public bool $is_active = true;

    #[Computed]
    public function sections(): LengthAwarePaginator
    {
        return Section::query()
            ->with(['program.division', 'academicYear'])
            ->orderByDesc('id')
            ->paginate(10);
    }

    /**
     * @return Collection<int, Program>
     */
    #[Computed]
    public function programs(): Collection
    {
        return Program::query()->with('division')->where('is_active', true)->orderBy('code')->get();
    }

    /**
     * @return Collection<int, AcademicYear>
     */
    #[Computed]
    public function academicYears(): Collection
    {
        return AcademicYear::query()->orderByDesc('name')->orderBy('semester')->get();
    }

    public function create(): void
    {
        $this->resetForm();
        Flux::modal('section-form')->show();
    }

    public function edit(int $sectionId): void
    {
        $section = Section::query()->findOrFail($sectionId);

        $this->editingId = $section->id;
        $this->program_id = $section->program_id;
        $this->academic_year_id = $section->academic_year_id;
        $this->year_level = $section->year_level;
        $this->name = $section->name;
        $this->is_active = $section->is_active;
        $this->resetValidation();

        Flux::modal('section-form')->show();
    }

    public function save(): void
    {
        $section = $this->editingId !== null
            ? Section::query()->findOrFail($this->editingId)
            : null;

        $validated = $this->validate([
            'program_id' => ['required', 'integer', 'exists:programs,id'],
            'academic_year_id' => ['nullable', 'integer', 'exists:academic_years,id'],
            'year_level' => ['required', 'integer', 'between:1,12'],
            'name' => ['required', 'string', 'max:60', Rule::unique('sections', 'name')->where(fn ($query) => $query->where('program_id', $this->program_id)->where('academic_year_id', $this->academic_year_id)->where('year_level', $this->year_level))->ignore($section?->id)],
            'is_active' => ['boolean'],
        ]);

        if ($section !== null) {
            $section->update($validated);
            AuditLog::record('section.updated', "Updated section {$section->name}.", $section);
        } else {
            $section = Section::query()->create($validated);
            AuditLog::record('section.created', "Created section {$section->name}.", $section);
        }

        unset($this->sections);

        Flux::modal('section-form')->close();
        Flux::toast(variant: 'success', text: $this->editingId === null ? __('Section created.') : __('Section updated.'));

        $this->resetForm();
    }

    public function delete(int $sectionId): void
    {
        $section = Section::query()->findOrFail($sectionId);

        if ($section->students()->exists()) {
            Flux::toast(variant: 'danger', text: __('Section is in use and cannot be deleted.'));

            return;
        }

        AuditLog::record('section.deleted', "Deleted section {$section->name}.", $section);
        $section->delete();

        unset($this->sections);

        Flux::toast(variant: 'success', text: __('Section deleted.'));
    }

    private function resetForm(): void
    {
        $this->editingId = null;
        $this->program_id = null;
        $this->academic_year_id = null;
        $this->year_level = null;
        $this->name = '';
        $this->is_active = true;
        $this->resetValidation();
    }
}; ?>

<div class="flex w-full flex-1 flex-col gap-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading level="1">{{ __('Sections') }}</flux:heading>
            <flux:subheading>{{ __('Manage sections per program/strand, year/grade level, and academic year.') }}</flux:subheading>
        </div>

        <flux:button variant="primary" icon="plus" wire:click="create">
            {{ __('Add section') }}
        </flux:button>
    </div>

    <flux:table :paginate="$this->sections">
        <flux:table.columns>
            <flux:table.column>{{ __('Section') }}</flux:table.column>
            <flux:table.column>{{ __('Program/Strand') }}</flux:table.column>
            <flux:table.column>{{ __('Year/Grade') }}</flux:table.column>
            <flux:table.column>{{ __('Academic year') }}</flux:table.column>
            <flux:table.column>{{ __('Status') }}</flux:table.column>
            <flux:table.column />
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($this->sections as $section)
                <flux:table.row :key="$section->id">
                    <flux:table.cell class="font-medium">{{ $section->name }}</flux:table.cell>
                    <flux:table.cell>{{ $section->program?->code ?? '—' }}</flux:table.cell>
                    <flux:table.cell>{{ $section->year_level }}</flux:table.cell>
                    <flux:table.cell>{{ $section->academicYear?->label() ?? '—' }}</flux:table.cell>
                    <flux:table.cell>
                        <flux:badge :color="$section->is_active ? 'green' : 'zinc'" size="sm">
                            {{ $section->is_active ? __('Active') : __('Inactive') }}
                        </flux:badge>
                    </flux:table.cell>
                    <flux:table.cell class="text-end">
                        <flux:button size="sm" variant="ghost" icon="pencil-square" wire:click="edit({{ $section->id }})">
                            {{ __('Edit') }}
                        </flux:button>

                        <flux:button size="sm" variant="ghost" wire:click="delete({{ $section->id }})">
                            {{ __('Delete') }}
                        </flux:button>
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="6">
                        <flux:text>{{ __('No sections yet.') }}</flux:text>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>

    <flux:modal name="section-form" class="w-[calc(100vw-2rem)] max-w-[32rem] md:w-[32rem]">
        <form wire:submit="save" class="space-y-6">
            <div>
                <flux:heading size="lg">
                    {{ $editingId === null ? __('New section') : __('Edit section') }}
                </flux:heading>
                <flux:subheading>{{ __('Sections are used for both College and SHS registration.') }}</flux:subheading>
            </div>

            <flux:select wire:model="program_id" :label="__('Program/Strand')" :placeholder="__('Select program/strand')">
                <flux:select.option value="">{{ __('Select program/strand') }}</flux:select.option>
                @foreach ($this->programs as $program)
                    <flux:select.option :value="$program->id">
                        {{ $program->division?->code ? $program->division->code.' — ' : '' }}{{ $program->code }} ({{ $program->name }})
                    </flux:select.option>
                @endforeach
            </flux:select>

            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model="year_level" :label="__('Year / Grade level')" type="number" min="1" max="12" required />
                <flux:input wire:model="name" :label="__('Section name')" type="text" placeholder="1A / G11 Amiable" required maxlength="60" />
            </div>

            <flux:select wire:model="academic_year_id" :label="__('Academic year (optional)')" :placeholder="__('No academic year')">
                <flux:select.option value="">{{ __('No academic year') }}</flux:select.option>
                @foreach ($this->academicYears as $year)
                    <flux:select.option :value="$year->id">{{ $year->label() }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:switch wire:model="is_active" :label="__('Active')" />

            <div class="flex flex-wrap justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost" class="w-full sm:w-auto">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button variant="primary" type="submit" class="w-full sm:w-auto">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
