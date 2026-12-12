<?php

use App\Models\AuditLog;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Audit log')] class extends Component {
    use WithPagination;

    #[Url]
    public string $search = '';

    #[Url]
    public string $actionFilter = '';

    /**
     * The audit entries, newest first.
     */
    #[Computed]
    public function logs(): LengthAwarePaginator
    {
        return AuditLog::query()
            ->with('user')
            ->when($this->search !== '', function ($query): void {
                $term = '%'.$this->search.'%';

                $query->where(function ($query) use ($term): void {
                    $query->where('description', 'like', $term)
                        ->orWhere('action', 'like', $term)
                        ->orWhere('ip_address', 'like', $term)
                        ->orWhereHas('user', fn ($user) => $user->where('name', 'like', $term)->orWhere('email', 'like', $term));
                });
            })
            ->when($this->actionFilter !== '', fn ($query) => $query->where('action', $this->actionFilter))
            ->latest('id')
            ->paginate(10);
    }

    /**
     * The distinct actions recorded so far, used to populate the filter.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function actions(): array
    {
        return AuditLog::query()
            ->distinct()
            ->orderBy('action')
            ->pluck('action')
            ->all();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedActionFilter(): void
    {
        $this->resetPage();
    }
}; ?>

<div class="flex w-full flex-1 flex-col gap-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading level="1">{{ __('Audit log') }}</flux:heading>
            <flux:subheading>{{ __('A chronological record of registrations, check-ins, approvals and account changes.') }}</flux:subheading>
        </div>

        <div class="flex flex-wrap items-end gap-3">
            <flux:select wire:model.live="actionFilter" class="w-52">
                <flux:select.option value="">{{ __('All actions') }}</flux:select.option>

                @foreach ($this->actions as $action)
                    <flux:select.option :value="$action">{{ $action }}</flux:select.option>
                @endforeach
            </flux:select>

            <flux:input
                wire:model.live.debounce.300ms="search"
                icon="magnifying-glass"
                :placeholder="__('Search description, user or IP')"
                class="w-72"
            />
        </div>
    </div>

    <flux:table :paginate="$this->logs">
        <flux:table.columns>
            <flux:table.column>{{ __('When') }}</flux:table.column>
            <flux:table.column>{{ __('Action') }}</flux:table.column>
            <flux:table.column>{{ __('Description') }}</flux:table.column>
            <flux:table.column>{{ __('By') }}</flux:table.column>
            <flux:table.column>{{ __('IP') }}</flux:table.column>
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($this->logs as $log)
                <flux:table.row :key="$log->id">
                    <flux:table.cell class="whitespace-nowrap">
                        {{ $log->created_at->format('M j, Y g:i A') }}
                    </flux:table.cell>

                    <flux:table.cell>
                        <flux:badge size="sm" color="zinc">{{ $log->action }}</flux:badge>
                    </flux:table.cell>

                    <flux:table.cell class="max-w-md">
                        <flux:text size="sm">{{ $log->description ?? '—' }}</flux:text>
                    </flux:table.cell>

                    <flux:table.cell>
                        <div class="grid">
                            <span>{{ $log->user?->name ?? __('System') }}</span>
                            <flux:text size="sm">{{ $log->user?->email ?? '' }}</flux:text>
                        </div>
                    </flux:table.cell>

                    <flux:table.cell class="whitespace-nowrap">
                        <flux:text size="sm">{{ $log->ip_address ?? '—' }}</flux:text>
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="5">
                        <flux:text>{{ __('No audit entries match this view yet.') }}</flux:text>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>
</div>
