<?php

use App\Models\AcademicYear;
use App\Models\AuditLog;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Academic Years')] class extends Component {
    use WithPagination;

    public ?int $editingId = null;

    public string $name = '';

    public ?string $semester = null;

    public bool $is_active = false;

    #[Computed]
    public function years(): LengthAwarePaginator
    {
        return AcademicYear::query()->orderByDesc('name')->orderBy('semester')->paginate(10);
    }

    public function create(): void
    {
        $this->resetForm();
        Flux::modal('academic-year-form')->show();
    }

    public function edit(int $yearId): void
    {
        $year = AcademicYear::query()->findOrFail($yearId);

        $this->editingId = $year->id;
        $this->name = $year->name;
        $this->semester = $year->semester;
        $this->is_active = $year->is_active;
        $this->resetValidation();

        Flux::modal('academic-year-form')->show();
    }

    public function save(): void
    {
        $year = $this->editingId !== null
            ? AcademicYear::query()->findOrFail($this->editingId)
            : null;

        $validated = $this->validate([
            'name' => ['required', 'string', 'max:20', Rule::unique('academic_years', 'name')->where(fn ($query) => $query->where('semester', $this->semester))->ignore($year?->id)],
            'semester' => ['nullable', 'string', 'max:30'],
            'is_active' => ['boolean'],
        ]);

        $validated['semester'] = $validated['semester'] ?: null;

        if ($year !== null) {
            $year->update($validated);
            AuditLog::record('academic_year.updated', "Updated academic year {$year->label()}.", $year);
        } else {
            $year = AcademicYear::query()->create($validated);
            AuditLog::record('academic_year.created', "Created academic year {$year->label()}.", $year);
        }

        if ($year->is_active) {
            AcademicYear::query()->whereKeyNot($year->id)->update(['is_active' => false]);
        }

        unset($this->years);

        Flux::modal('academic-year-form')->close();
        Flux::toast(variant: 'success', text: $this->editingId === null ? __('Academic year created.') : __('Academic year updated.'));

        $this->resetForm();
    }

    public function delete(int $yearId): void
    {
        $year = AcademicYear::query()->findOrFail($yearId);

        if ($year->sections()->exists() || $year->students()->exists()) {
            Flux::toast(variant: 'danger', text: __('Academic year is in use and cannot be deleted.'));

            return;
        }

        AuditLog::record('academic_year.deleted', "Deleted academic year {$year->label()}.", $year);
        $year->delete();

        unset($this->years);

        Flux::toast(variant: 'success', text: __('Academic year deleted.'));
    }

    private function resetForm(): void
    {
        $this->editingId = null;
        $this->name = '';
        $this->semester = null;
        $this->is_active = false;
        $this->resetValidation();
    }
}; ?>

<div class="flex w-full flex-1 flex-col gap-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading level="1">{{ __('Academic Years') }}</flux:heading>
            <flux:subheading>{{ __('Manage school years and semesters used for student registration and attendance records.') }}</flux:subheading>
        </div>

        <flux:button variant="primary" icon="plus" wire:click="create">
            {{ __('Add academic year') }}
        </flux:button>
    </div>

    <flux:table :paginate="$this->years">
        <flux:table.columns>
            <flux:table.column>{{ __('School year') }}</flux:table.column>
            <flux:table.column>{{ __('Semester') }}</flux:table.column>
            <flux:table.column>{{ __('Status') }}</flux:table.column>
            <flux:table.column />
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($this->years as $year)
                <flux:table.row :key="$year->id">
                    <flux:table.cell class="font-medium">{{ $year->name }}</flux:table.cell>
                    <flux:table.cell>{{ $year->semester ?? '—' }}</flux:table.cell>
                    <flux:table.cell>
                        <flux:badge :color="$year->is_active ? 'green' : 'zinc'" size="sm">
                            {{ $year->is_active ? __('Active') : __('Inactive') }}
                        </flux:badge>
                    </flux:table.cell>
                    <flux:table.cell class="text-end">
                        <flux:button size="sm" variant="ghost" icon="pencil-square" wire:click="edit({{ $year->id }})">
                            {{ __('Edit') }}
                        </flux:button>

                        <flux:button size="sm" variant="ghost" wire:click="delete({{ $year->id }})">
                            {{ __('Delete') }}
                        </flux:button>
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="4">
                        <flux:text>{{ __('No academic years yet.') }}</flux:text>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>

    <flux:modal name="academic-year-form" class="w-[calc(100vw-2rem)] max-w-[28rem] md:w-[28rem]">
        <form wire:submit="save" class="space-y-6">
            <div>
                <flux:heading size="lg">
                    {{ $editingId === null ? __('New academic year') : __('Edit academic year') }}
                </flux:heading>
                <flux:subheading>{{ __('Set the school year and optional semester. Only one academic year can be active at a time.') }}</flux:subheading>
            </div>

            <flux:input wire:model="name" :label="__('School year')" type="text" placeholder="2025-2026" required maxlength="20" />
            <flux:input wire:model="semester" :label="__('Semester (optional)')" type="text" placeholder="1st Semester" maxlength="30" />
            <flux:switch wire:model="is_active" :label="__('Active academic year')" />

            <div class="flex flex-wrap justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost" class="w-full sm:w-auto">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button variant="primary" type="submit" class="w-full sm:w-auto">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
