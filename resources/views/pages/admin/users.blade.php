<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\User;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Users')] class extends Component {
    use WithPagination;
    public string $search = '';

    public string $roleFilter = '';

    public function mount(): void
    {
        $routeName = request()->route()->getName();
        if (str_ends_with($routeName, '.admin')) {
            $this->roleFilter = UserRole::Admin->value;
        } elseif (str_ends_with($routeName, '.students')) {
            $this->roleFilter = UserRole::Student->value;
        } elseif (str_ends_with($routeName, '.organizers')) {
            $this->roleFilter = UserRole::Organizer->value;
        } elseif (str_ends_with($routeName, '.officers')) {
            $this->roleFilter = UserRole::Officer->value;
        }
    }

    #[Computed]
    public function users(): LengthAwarePaginator
    {
        return User::query()
            ->when($this->search !== '', function ($query): void {
                $term = '%'.$this->search.'%';

                $query->where(fn ($user) => $user->where('name', 'like', $term)->orWhere('email', 'like', $term));
            })
            ->when($this->roleFilter !== '', fn ($query) => $query->where('role', $this->roleFilter))
            ->orderBy('name')
            ->paginate(10);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedRoleFilter(): void
    {
        $this->resetPage();
    }

    public function updateRole(int $userId, string $role): void
    {
        $target = UserRole::tryFrom($role);

        if ($target === null) {
            return;
        }

        $user = User::query()->findOrFail($userId);

        if ($user->id === Auth::id()) {
            Flux::toast(variant: 'danger', text: __('You cannot change your own role.'));

            return;
        }

        if ($user->role === $target) {
            return;
        }

        $previous = $user->role;

        $user->role = $target;
        $user->save();

        AuditLog::record('user.role_changed', "Changed role of {$user->name} from {$previous->shortLabel()} to {$target->shortLabel()}.", $user, [
            'from' => $previous->value,
            'to' => $target->value,
        ]);

        unset($this->users);

        Flux::toast(variant: 'success', text: __('Role updated.'));
    }

    public function toggleActive(int $userId): void
    {
        $user = User::query()->findOrFail($userId);

        if ($user->id === Auth::id()) {
            Flux::toast(variant: 'danger', text: __('You cannot deactivate your own account.'));

            return;
        }

        $user->is_active = ! $user->is_active;
        $user->save();

        AuditLog::record(
            $user->is_active ? 'user.activated' : 'user.deactivated',
            "Changed account status for {$user->name}.",
            $user,
        );

        unset($this->users);

        Flux::toast(variant: 'success', text: __('Account status updated.'));
    }
}; ?>

<div class="flex w-full flex-1 flex-col gap-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading level="1">{{ __('Users') }}</flux:heading>
            <flux:subheading>{{ __('Manage account roles and activation. Student profiles are managed on the Students page.') }}</flux:subheading>
        </div>

        <div class="flex items-end gap-3">
            <flux:select wire:model.live="roleFilter" class="w-48">
                <flux:select.option value="">{{ __('All roles') }}</flux:select.option>

                @foreach (UserRole::options() as $value => $label)
                    <flux:select.option :value="$value">{{ $label }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Search name or email')" class="w-64" />
        </div>
    </div>

    <flux:table :paginate="$this->users">
        <flux:table.columns>
            <flux:table.column>{{ __('Name') }}</flux:table.column>
            <flux:table.column>{{ __('Role') }}</flux:table.column>
            <flux:table.column>{{ __('Status') }}</flux:table.column>
            <flux:table.column />
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($this->users as $user)
                <flux:table.row :key="$user->id">
                    <flux:table.cell>
                        <div class="grid">
                            <span class="font-medium">{{ $user->name }}</span>
                            <flux:text size="sm">{{ $user->email }}</flux:text>
                        </div>
                    </flux:table.cell>

                    <flux:table.cell>
                        <flux:select
                            class="w-48"
                            :disabled="$user->id === auth()->id()"
                            wire:change="updateRole({{ $user->id }}, $event.target.value)"
                        >
                            @foreach (UserRole::cases() as $role)
                                <flux:select.option :value="$role->value" :selected="$user->role === $role">
                                    {{ $role->label() }}
                                </flux:select.option>
                            @endforeach
                        </flux:select>
                    </flux:table.cell>

                    <flux:table.cell>
                        <flux:badge :color="$user->is_active ? 'green' : 'red'" size="sm">
                            {{ $user->is_active ? __('Active') : __('Inactive') }}
                        </flux:badge>
                    </flux:table.cell>

                    <flux:table.cell class="text-end">
                        <flux:button
                            size="sm"
                            variant="ghost"
                            :disabled="$user->id === auth()->id()"
                            wire:click="toggleActive({{ $user->id }})"
                        >
                            {{ $user->is_active ? __('Deactivate') : __('Activate') }}
                        </flux:button>
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="4">
                        <flux:text>{{ __('No users found.') }}</flux:text>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</div>
