<?php

use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Division;
use App\Models\Program;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Programs & Strands')] class extends Component {
    use WithPagination;

    public ?int $editingId = null;

    public ?int $division_id = null;

    public ?int $department_id = null;

    public string $code = '';

    public string $name = '';

    public bool $is_active = true;

    #[Computed]
    public function programs(): LengthAwarePaginator
    {
        return Program::query()->with(['division', 'department'])->orderBy('code')->paginate(10);
    }

    /**
     * @return Collection<int, Division>
     */
    #[Computed]
    public function divisions(): Collection
    {
        return Division::query()->where('is_active', true)->orderBy('name')->get();
    }

    /**
     * @return Collection<int, Department>
     */
    #[Computed]
    public function departments(): Collection
    {
        return Department::query()
            ->when($this->division_id !== null, fn ($query) => $query->where('division_id', $this->division_id))
            ->orderBy('name')
            ->get();
    }

    public function create(): void
    {
        $this->resetForm();
        Flux::modal('program-form')->show();
    }

    public function edit(int $programId): void
    {
        $program = Program::query()->findOrFail($programId);

        $this->editingId = $program->id;
        $this->division_id = $program->division_id;
        $this->department_id = $program->department_id;
        $this->code = $program->code;
        $this->name = $program->name;
        $this->is_active = $program->is_active;
        $this->resetValidation();

        Flux::modal('program-form')->show();
    }

    public function updatedDivisionId(): void
    {
        $this->department_id = null;
        unset($this->departments);
    }

    public function save(): void
    {
        $program = $this->editingId !== null
            ? Program::query()->findOrFail($this->editingId)
            : null;

        $validated = $this->validate([
            'division_id' => ['required', 'integer', 'exists:divisions,id'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'code' => ['required', 'string', 'max:40', Rule::unique('programs', 'code')->where(fn ($query) => $query->where('division_id', $this->division_id))->ignore($program?->id)],
            'name' => ['required', 'string', 'max:160'],
            'is_active' => ['boolean'],
        ]);

        if ($program !== null) {
            $program->update($validated);
            AuditLog::record('program.updated', "Updated program {$program->code}.", $program);
        } else {
            $program = Program::query()->create($validated);
            AuditLog::record('program.created', "Created program {$program->code}.", $program);
        }

        unset($this->programs);

        Flux::modal('program-form')->close();
        Flux::toast(variant: 'success', text: $this->editingId === null ? __('Program created.') : __('Program updated.'));

        $this->resetForm();
    }

    public function delete(int $programId): void
    {
        $program = Program::query()->findOrFail($programId);

        if ($program->sections()->exists() || $program->students()->exists()) {
            Flux::toast(variant: 'danger', text: __('Program is in use and cannot be deleted.'));

            return;
        }

        AuditLog::record('program.deleted', "Deleted program {$program->code}.", $program);
        $program->delete();

        unset($this->programs);

        Flux::toast(variant: 'success', text: __('Program deleted.'));
    }

    private function resetForm(): void
    {
        $this->editingId = null;
        $this->division_id = null;
        $this->department_id = null;
        $this->code = '';
        $this->name = '';
        $this->is_active = true;
        $this->resetValidation();
        unset($this->departments);
    }
}; ?>

<div class="flex w-full flex-1 flex-col gap-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading level="1">{{ __('Programs & Strands') }}</flux:heading>
            <flux:subheading>{{ __('Manage College programs and SHS strands used in student registration.') }}</flux:subheading>
        </div>

        <flux:button variant="primary" icon="plus" wire:click="create">
            {{ __('Add program/strand') }}
        </flux:button>
    </div>

    <flux:table :paginate="$this->programs">
        <flux:table.columns>
            <flux:table.column>{{ __('Code') }}</flux:table.column>
            <flux:table.column>{{ __('Name') }}</flux:table.column>
            <flux:table.column>{{ __('Division') }}</flux:table.column>
            <flux:table.column>{{ __('Department') }}</flux:table.column>
            <flux:table.column>{{ __('Status') }}</flux:table.column>
            <flux:table.column />
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($this->programs as $program)
                <flux:table.row :key="$program->id">
                    <flux:table.cell class="font-medium">{{ $program->code }}</flux:table.cell>
                    <flux:table.cell>{{ $program->name }}</flux:table.cell>
                    <flux:table.cell>{{ $program->division?->code ?? '—' }}</flux:table.cell>
                    <flux:table.cell>{{ $program->department?->code ?? '—' }}</flux:table.cell>
                    <flux:table.cell>
                        <flux:badge :color="$program->is_active ? 'green' : 'zinc'" size="sm">
                            {{ $program->is_active ? __('Active') : __('Inactive') }}
                        </flux:badge>
                    </flux:table.cell>
                    <flux:table.cell class="text-end">
                        <flux:button size="sm" variant="ghost" icon="pencil-square" wire:click="edit({{ $program->id }})">
                            {{ __('Edit') }}
                        </flux:button>

                        <flux:button size="sm" variant="ghost" wire:click="delete({{ $program->id }})">
                            {{ __('Delete') }}
                        </flux:button>
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="6">
                        <flux:text>{{ __('No programs or strands yet.') }}</flux:text>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>

    <flux:modal name="program-form" class="w-[calc(100vw-2rem)] max-w-[32rem] md:w-[32rem]">
        <form wire:submit="save" class="space-y-6">
            <div>
                <flux:heading size="lg">
                    {{ $editingId === null ? __('New program/strand') : __('Edit program/strand') }}
                </flux:heading>
                <flux:subheading>{{ __('College uses Program/Course. SHS uses Strand.') }}</flux:subheading>
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <flux:select wire:model.live="division_id" :label="__('Division')" :placeholder="__('Select division')">
                    <flux:select.option value="">{{ __('Select division') }}</flux:select.option>
                    @foreach ($this->divisions as $division)
                        <flux:select.option :value="$division->id">{{ $division->code }} — {{ $division->name }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:select wire:model="department_id" :label="__('Department (optional)')" :placeholder="__('No department')">
                    <flux:select.option value="">{{ __('No department') }}</flux:select.option>
                    @foreach ($this->departments as $department)
                        <flux:select.option :value="$department->id">{{ $department->code }} — {{ $department->name }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model="code" :label="__('Code')" type="text" placeholder="BSIT / ABM" required maxlength="40" />
                <flux:input wire:model="name" :label="__('Name')" type="text" required maxlength="160" />
            </div>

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
