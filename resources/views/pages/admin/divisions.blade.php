<?php

use App\Models\AuditLog;
use App\Models\Division;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Divisions')] class extends Component
{
    use WithPagination;

    public ?int $editingId = null;

    public string $code = '';

    public string $name = '';

    public bool $is_active = true;

    #[Computed]
    public function divisions(): LengthAwarePaginator
    {
        return Division::query()
            ->withCount('departments')
            ->orderBy('name')
            ->paginate(10);
    }

    public function create(): void
    {
        $this->resetValidation();
        $this->editingId = null;
        $this->code = '';
        $this->name = '';
        $this->is_active = true;

        Flux::modal('division-form')->show();
    }

    public function edit(int $divisionId): void
    {
        $division = Division::query()->findOrFail($divisionId);

        $this->resetValidation();
        $this->editingId = $division->id;
        $this->code = $division->code;
        $this->name = $division->name;
        $this->is_active = $division->is_active;

        Flux::modal('division-form')->show();
    }

    public function save(): void
    {
        $validated = $this->validate([
            'code' => ['required', 'string', 'max:20', Rule::unique('divisions', 'code')->ignore($this->editingId)],
            'name' => ['required', 'string', 'max:255'],
            'is_active' => ['boolean'],
        ]);

        $validated['code'] = strtoupper(trim($validated['code']));

        if ($this->editingId !== null) {
            $division = Division::query()->findOrFail($this->editingId);
            $division->update($validated);

            AuditLog::record('division.updated', "Updated division {$division->name}.", $division);

            Flux::toast(variant: 'success', text: __('Division updated.'));
        } else {
            $division = Division::create($validated);

            AuditLog::record('division.created', "Created division {$division->name}.", $division);

            Flux::toast(variant: 'success', text: __('Division created.'));
        }

        unset($this->divisions);

        Flux::modal('division-form')->close();
    }

    public function delete(int $divisionId): void
    {
        $division = Division::query()->findOrFail($divisionId);

        if ($division->departments()->exists()) {
            Flux::toast(variant: 'danger', text: __('Cannot delete a division that still has departments assigned.'));

            return;
        }

        $division->delete();

        AuditLog::record('division.deleted', "Deleted division {$division->name}.");

        unset($this->divisions);

        Flux::toast(variant: 'success', text: __('Division deleted.'));
    }
}; ?>

<div class="flex w-full flex-1 flex-col gap-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading level="1">{{ __('Divisions') }}</flux:heading>
            <flux:subheading>{{ __('Manage academic divisions such as College and Senior High School.') }}</flux:subheading>
        </div>

        <flux:button variant="primary" icon="plus" wire:click="create">
            {{ __('Add division') }}
        </flux:button>
    </div>

    <flux:table :paginate="$this->divisions">
        <flux:table.columns>
            <flux:table.column>{{ __('Code') }}</flux:table.column>
            <flux:table.column>{{ __('Name') }}</flux:table.column>
            <flux:table.column>{{ __('Status') }}</flux:table.column>
            <flux:table.column>{{ __('Departments') }}</flux:table.column>
            <flux:table.column />
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($this->divisions as $division)
                <flux:table.row :key="$division->id">
                    <flux:table.cell class="font-medium">{{ $division->code }}</flux:table.cell>
                    <flux:table.cell>{{ $division->name }}</flux:table.cell>
                    <flux:table.cell>
                        <flux:badge :color="$division->is_active ? 'green' : 'zinc'" size="sm">
                            {{ $division->is_active ? __('Active') : __('Inactive') }}
                        </flux:badge>
                    </flux:table.cell>
                    <flux:table.cell>{{ $division->departments_count }}</flux:table.cell>
                    <flux:table.cell class="text-end">
                        <div class="flex flex-wrap justify-end gap-1">
                            <flux:button size="sm" variant="ghost" icon="pencil-square" wire:click="edit({{ $division->id }})">
                                {{ __('Edit') }}
                            </flux:button>

                            <flux:button
                                size="sm"
                                variant="ghost"
                                icon="trash"
                                wire:click="delete({{ $division->id }})"
                                wire:confirm="{{ __('Delete this division?') }}"
                            >
                                {{ __('Delete') }}
                            </flux:button>
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="5">
                        <flux:text>{{ __('No divisions yet. Add your first division to get started.') }}</flux:text>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>

    <flux:modal name="division-form" class="w-full max-w-md">
        <form wire:submit="save" class="space-y-6">
            <div>
                <flux:heading size="lg">
                    {{ $editingId === null ? __('New division') : __('Edit division') }}
                </flux:heading>
                <flux:subheading>{{ __('Codes are unique, for example COLLEGE or SHS.') }}</flux:subheading>
            </div>

            <flux:input wire:model="code" :label="__('Code')" type="text" required maxlength="20" />

            <flux:input wire:model="name" :label="__('Name')" type="text" required />

            <flux:switch wire:model="is_active" :label="__('Active')" />

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button variant="primary" type="submit">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
