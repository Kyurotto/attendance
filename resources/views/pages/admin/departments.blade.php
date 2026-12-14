<?php

use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Division;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Departments')] class extends Component
{
    use WithPagination;

    public ?int $editingId = null;

    public ?int $division_id = null;

    public string $code = '';

    public string $name = '';

    #[Computed]
    public function divisions(): Collection
    {
        return Division::query()->orderBy('name')->get(['id', 'name']);
    }

    #[Computed]
    public function departments(): LengthAwarePaginator
    {
        return Department::query()
            ->with('division')
            ->withCount('students')
            ->orderBy('name')
            ->paginate(10);
    }

    public function create(): void
    {
        $this->resetValidation();
        $this->editingId = null;
        $this->division_id = null;
        $this->code = '';
        $this->name = '';

        Flux::modal('department-form')->show();
    }

    public function edit(int $departmentId): void
    {
        $department = Department::query()->findOrFail($departmentId);

        $this->resetValidation();
        $this->editingId = $department->id;
        $this->division_id = $department->division_id;
        $this->code = $department->code;
        $this->name = $department->name;

        Flux::modal('department-form')->show();
    }

    public function save(): void
    {
        $validated = $this->validate([
            'division_id' => ['nullable', 'integer', 'exists:divisions,id'],
            'code' => ['required', 'string', 'max:20', Rule::unique('departments', 'code')->ignore($this->editingId)],
            'name' => ['required', 'string', 'max:255'],
        ]);

        $validated['code'] = strtoupper(trim($validated['code']));

        if ($this->editingId !== null) {
            $department = Department::query()->findOrFail($this->editingId);
            $department->update($validated);

            AuditLog::record('department.updated', "Updated department {$department->name}.", $department);

            Flux::toast(variant: 'success', text: __('Department updated.'));
        } else {
            $department = Department::create($validated);

            AuditLog::record('department.created', "Created department {$department->name}.", $department);

            Flux::toast(variant: 'success', text: __('Department created.'));
        }

        unset($this->departments);

        Flux::modal('department-form')->close();
    }

    public function delete(int $departmentId): void
    {
        $department = Department::query()->findOrFail($departmentId);

        if ($department->students()->exists()) {
            Flux::toast(variant: 'danger', text: __('Cannot delete a department that still has students assigned.'));

            return;
        }

        $department->delete();

        AuditLog::record('department.deleted', "Deleted department {$department->name}.");

        unset($this->departments);

        Flux::toast(variant: 'success', text: __('Department deleted.'));
    }
}; ?>

<div class="flex w-full flex-1 flex-col gap-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading level="1">{{ __('Departments') }}</flux:heading>
            <flux:subheading>{{ __('Departments group students for filtering and attendance reports.') }}</flux:subheading>
        </div>

        <flux:button variant="primary" icon="plus" wire:click="create">
            {{ __('Add department') }}
        </flux:button>
    </div>

    <flux:table :paginate="$this->departments">
        <flux:table.columns>
            <flux:table.column>{{ __('Code') }}</flux:table.column>
            <flux:table.column>{{ __('Name') }}</flux:table.column>
            <flux:table.column>{{ __('Division') }}</flux:table.column>
            <flux:table.column>{{ __('Students') }}</flux:table.column>
            <flux:table.column />
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($this->departments as $department)
                <flux:table.row :key="$department->id">
                    <flux:table.cell class="font-medium">{{ $department->code }}</flux:table.cell>
                    <flux:table.cell>{{ $department->name }}</flux:table.cell>
                    <flux:table.cell>{{ $department->division?->name ?? __('—') }}</flux:table.cell>
                    <flux:table.cell>{{ $department->students_count }}</flux:table.cell>
                    <flux:table.cell class="text-end">
                        <div class="flex flex-wrap justify-end gap-1">
                            <flux:button size="sm" variant="ghost" icon="pencil-square" wire:click="edit({{ $department->id }})">
                                {{ __('Edit') }}
                            </flux:button>

                            <flux:button
                                size="sm"
                                variant="ghost"
                                icon="trash"
                                wire:click="delete({{ $department->id }})"
                                wire:confirm="{{ __('Delete this department?') }}"
                            >
                                {{ __('Delete') }}
                            </flux:button>
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="5">
                        <flux:text>{{ __('No departments yet. Add your first department to get started.') }}</flux:text>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>

    <flux:modal name="department-form" class="w-full max-w-md">
        <form wire:submit="save" class="space-y-6">
            <div>
                <flux:heading size="lg">
                    {{ $editingId === null ? __('New department') : __('Edit department') }}
                </flux:heading>
                <flux:subheading>{{ __('Codes are unique, for example CCS or CBA.') }}</flux:subheading>
            </div>

            <flux:select wire:model="division_id" :label="__('Division')" :placeholder="__('No division')">
                <flux:select.option value="">{{ __('No division') }}</flux:select.option>
                @foreach ($this->divisions as $division)
                    <flux:select.option :value="$division->id">{{ $division->name }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:input wire:model="code" :label="__('Code')" type="text" required maxlength="20" />

            <flux:input wire:model="name" :label="__('Name')" type="text" required />

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button variant="primary" type="submit">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
