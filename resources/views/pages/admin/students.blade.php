<?php

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Student;
use App\Models\User;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Students')] class extends Component {
    public ?int $editingId = null;

    public string $search = '';

    public string $name = '';

    public string $email = '';

    public string $password = '';

    public string $student_no = '';

    public ?int $department_id = null;

    public string $program = '';

    public ?int $year_level = null;

    /**
     * @return Collection<int, Student>
     */
    #[Computed]
    public function students(): Collection
    {
        return Student::query()
            ->with(['user', 'department'])
            ->when($this->search !== '', function ($query): void {
                $term = '%'.$this->search.'%';

                $query->where('student_no', 'like', $term)
                    ->orWhereHas('user', fn ($user) => $user->where('name', 'like', $term)->orWhere('email', 'like', $term));
            })
            ->latest('id')
            ->get();
    }

    /**
     * @return Collection<int, Department>
     */
    #[Computed]
    public function departments(): Collection
    {
        return Department::query()->orderBy('name')->get();
    }

    public function create(): void
    {
        $this->resetValidation();
        $this->editingId = null;
        $this->name = '';
        $this->email = '';
        $this->password = '';
        $this->student_no = '';
        $this->department_id = null;
        $this->program = '';
        $this->year_level = null;

        Flux::modal('student-form')->show();
    }

    public function edit(int $studentId): void
    {
        $student = Student::query()->with('user')->findOrFail($studentId);

        $this->resetValidation();
        $this->editingId = $student->id;
        $this->name = $student->user->name;
        $this->email = $student->user->email;
        $this->password = '';
        $this->student_no = $student->student_no;
        $this->department_id = $student->department_id;
        $this->program = (string) $student->program;
        $this->year_level = $student->year_level;

        Flux::modal('student-form')->show();
    }

    public function save(): void
    {
        $student = $this->editingId !== null
            ? Student::query()->findOrFail($this->editingId)
            : null;

        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($student?->user_id)],
            'password' => [$student === null ? 'required' : 'nullable', 'string', 'min:8'],
            'student_no' => ['required', 'string', 'max:30', Rule::unique('students', 'student_no')->ignore($student?->id)],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'program' => ['nullable', 'string', 'max:120'],
            'year_level' => ['nullable', 'integer', 'between:1,6'],
        ]);

        DB::transaction(function () use ($validated, $student): void {
            if ($student !== null) {
                $student->user->update([
                    'name' => $validated['name'],
                    'email' => $validated['email'],
                ]);

                if (($validated['password'] ?? '') !== '') {
                    $student->user->update(['password' => $validated['password']]);
                }

                $student->update([
                    'student_no' => $validated['student_no'],
                    'department_id' => $validated['department_id'] ?? null,
                    'program' => $validated['program'] ?? null,
                    'year_level' => $validated['year_level'] ?? null,
                ]);

                AuditLog::record('student.updated', "Updated student {$student->student_no}.", $student);

                return;
            }

            $user = User::query()->create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'password' => $validated['password'],
            ]);

            $user->role = UserRole::Student;
            $user->is_active = true;
            $user->save();

            $created = Student::query()->create([
                'user_id' => $user->id,
                'student_no' => $validated['student_no'],
                'department_id' => $validated['department_id'] ?? null,
                'program' => $validated['program'] ?? null,
                'year_level' => $validated['year_level'] ?? null,
            ]);

            AuditLog::record('student.created', "Created student {$created->student_no}.", $created);
        });

        unset($this->students);

        Flux::modal('student-form')->close();

        Flux::toast(variant: 'success', text: $student === null ? __('Student created.') : __('Student updated.'));
    }

    public function toggleActive(int $studentId): void
    {
        $student = Student::query()->with('user')->findOrFail($studentId);

        $student->user->is_active = ! $student->user->is_active;
        $student->user->save();

        AuditLog::record(
            $student->user->is_active ? 'student.activated' : 'student.deactivated',
            "Changed account status for student {$student->student_no}.",
            $student,
        );

        unset($this->students);

        Flux::toast(variant: 'success', text: __('Account status updated.'));
    }
}; ?>

<div class="flex w-full flex-1 flex-col gap-6">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading level="1">{{ __('Students') }}</flux:heading>
            <flux:subheading>{{ __('Student accounts and academic details used in attendance reports.') }}</flux:subheading>
        </div>

        <div class="flex items-end gap-3">
            <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Search name, email, or student no.')" class="w-64" />

            <flux:button variant="primary" icon="plus" wire:click="create">
                {{ __('Add student') }}
            </flux:button>
        </div>
    </div>

    <flux:table>
        <flux:table.columns>
            <flux:table.column>{{ __('Student no.') }}</flux:table.column>
            <flux:table.column>{{ __('Name') }}</flux:table.column>
            <flux:table.column>{{ __('Department') }}</flux:table.column>
            <flux:table.column>{{ __('Program') }}</flux:table.column>
            <flux:table.column>{{ __('Status') }}</flux:table.column>
            <flux:table.column />
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($this->students as $student)
                <flux:table.row :key="$student->id">
                    <flux:table.cell class="font-medium">{{ $student->student_no }}</flux:table.cell>
                    <flux:table.cell>
                        <div class="grid">
                            <span>{{ $student->user->name }}</span>
                            <flux:text size="sm">{{ $student->user->email }}</flux:text>
                        </div>
                    </flux:table.cell>
                    <flux:table.cell>{{ $student->department?->code ?? '—' }}</flux:table.cell>
                    <flux:table.cell>{{ $student->program ?? '—' }}</flux:table.cell>
                    <flux:table.cell>
                        <flux:badge :color="$student->user->is_active ? 'green' : 'red'" size="sm">
                            {{ $student->user->is_active ? __('Active') : __('Inactive') }}
                        </flux:badge>
                    </flux:table.cell>
                    <flux:table.cell class="text-end">
                        <flux:button size="sm" variant="ghost" icon="pencil-square" wire:click="edit({{ $student->id }})">
                            {{ __('Edit') }}
                        </flux:button>

                        <flux:button size="sm" variant="ghost" wire:click="toggleActive({{ $student->id }})">
                            {{ $student->user->is_active ? __('Deactivate') : __('Activate') }}
                        </flux:button>
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="6">
                        <flux:text>{{ __('No students found.') }}</flux:text>
                    </flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>

    <flux:modal name="student-form" class="md:w-[32rem]">
        <form wire:submit="save" class="space-y-6">
            <div>
                <flux:heading size="lg">
                    {{ $editingId === null ? __('New student') : __('Edit student') }}
                </flux:heading>
                <flux:subheading>{{ __('The account is created with the student role.') }}</flux:subheading>
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model="name" :label="__('Full name')" type="text" required />
                <flux:input wire:model="email" :label="__('Email')" type="email" required />
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model="student_no" :label="__('Student number')" type="text" required maxlength="30" />

                <flux:input
                    wire:model="password"
                    :label="__('Password')"
                    type="password"
                    :description="$editingId === null ? __('At least 8 characters.') : __('Leave blank to keep the current password.')"
                />
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <flux:select wire:model="department_id" :label="__('Department')" :placeholder="__('No department')">
                    <flux:select.option value="">{{ __('No department') }}</flux:select.option>

                    @foreach ($this->departments as $department)
                        <flux:select.option :value="$department->id">
                            {{ $department->code }} — {{ $department->name }}
                        </flux:select.option>
                    @endforeach
                </flux:select>

                <flux:input wire:model="program" :label="__('Program')" type="text" placeholder="BSIT" maxlength="120" />
            </div>

            <flux:input wire:model="year_level" :label="__('Year level')" type="number" min="1" max="6" />

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button variant="primary" type="submit">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
