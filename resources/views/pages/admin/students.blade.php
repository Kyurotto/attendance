<?php

use App\Enums\UserRole;
use App\Exports\StudentsImport;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Student;
use App\Models\User;
use Flux\Flux;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use Maatwebsite\Excel\Excel as ExcelType;
use Maatwebsite\Excel\Exceptions\NoTypeDetectedException;
use PhpOffice\PhpSpreadsheet\Reader\Exception as ReaderException;

new #[Title('Students')] class extends Component {
    use WithFileUploads;
    use WithPagination;

    public ?int $editingId = null;

    public string $search = '';

    public string $name = '';

    public string $email = '';

    public string $password = '';

    public string $student_no = '';

    public ?int $department_id = null;

    public string $program = '';

    public string $section = '';

    public ?int $year_level = null;

    public ?string $defaultImportPassword = 'student123';

    public ?string $defaultImportPasswordConfirmation = '';

    public function validatePasswordConfirmation(): void
    {
        $this->resetErrorBag('defaultImportPasswordConfirmation');

        if ($this->defaultImportPassword === null || $this->defaultImportPassword === '' || $this->defaultImportPassword !== $this->defaultImportPasswordConfirmation) {
            $this->addError('defaultImportPasswordConfirmation', __('The passwords must match.'));
        }
    }

    /** @var UploadedFile|null */
    public $file = null;

    /**
     * Preview rows parsed from the uploaded file (plain arrays so Livewire
     * can dehydrate/hydrate them across requests). Nothing is written to
     * the database until confirmImport() is called.
     *
     * @var array<int, array{student_no: string, name: string, email: string, department_id: int|null, department_code: string|null, program: string|null, year_level: int|null, is_active: bool, password: string|null}>|null
     */
    public ?array $importedStudents = null;

    public ?int $editingImportedIndex = null;

    public string $importedName = '';

    public string $importedEmail = '';

    public string $importedPassword = '';

    public string $importedStudentNo = '';

    public ?int $importedDepartmentId = null;

    public string $importedProgram = '';

    public ?int $importedYearLevel = null;

    public string $importedSection = '';

    #[Computed]
    public function students(): LengthAwarePaginator
    {
        return Student::query()
            ->with(['user', 'department'])
            ->when($this->search !== '', function ($query): void {
                $term = '%'.$this->search.'%';

                $query->where('student_no', 'like', $term)
                    ->orWhereHas('user', fn ($user) => $user->where('name', 'like', $term)->orWhere('email', 'like', $term));
            })
            // Imported students arrive in file order, so the list used to be
            // one unsorted block. Group it: college programs first, then
            // senior high, then rows without a program.
            ->orderByRaw("case
                when coalesce(students.program, '') in ('', 'N/A') then 2
                when students.program like 'SHS-%' then 1
                else 0
            end")
            ->orderBy('students.program')
            ->orderBy('students.id')
            ->paginate(10);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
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
        $this->resetForNewStudent();
        Flux::modal('student-form')->show();
    }

    /**
     * Laravel Excel picks its reader from the file name, so a real .xlsx named
     * "...csv" (common in school exports) was handed to the CSV reader and
     * threw "Invalid Spreadsheet file". Detect the format from the bytes.
     */
    private function readerType(UploadedFile $file): string
    {
        $magic = (string) file_get_contents($file->getRealPath(), false, null, 0, 4);

        return match (true) {
            str_starts_with($magic, "PK\x03\x04") => ExcelType::XLSX,
            str_starts_with($magic, "\xD0\xCF\x11\xE0") => ExcelType::XLS,
            default => ExcelType::CSV,
        };
    }

    public function importModal(): void
    {
        $this->resetForNewStudent();
        Flux::modal('import-form')->show();
    }

    public function import(): void
    {
        $this->validate([
            'file' => ['required', 'file', 'mimes:xlsx,csv,xls', 'max:10240'],
        ], [
            'file.max' => __('The file is too large. Please upload an Excel or CSV file no larger than 10 MB.'),
            'file.mimes' => __('Please upload an Excel (.xlsx, .xls) or CSV file.'),
        ]);

        $this->validatePasswordConfirmation();

        if ($this->getErrorBag()->isNotEmpty()) {
            return;
        }

        $import = new StudentsImport((string) $this->defaultImportPassword);

        // Laravel Excel reads empty cells by default, which blows a wide
        // multi-sheet Masterlist up to ~390 MB. Skipping them keeps the same
        // 337 rows for that workbook at 68 MB. Blank cells still parse as ''.
        config(['excel.imports.ignore_empty' => true]);

        try {
            $import->import($this->file, null, $this->readerType($this->file));
        } catch (ReaderException|NoTypeDetectedException $e) {
            report($e);
            $this->addError('file', __('That file could not be read as a spreadsheet. Open it in Excel or Google Sheets, save it as .xlsx or .csv, and upload it again.'));

            return;
        }

        if ($import->parsedRows === []) {
            $this->addError('file', __('No student rows were found in that file. Use a header row like ID Number / Last Name / First Name (Masterlist) or student_no / name / email, followed by student rows.'));

            return;
        }

        $this->importedStudents = $import->parsedRows;
        $this->file = null;

        Flux::modal('import-form')->close();
        Flux::modal('import-preview')->show();
    }

    public function confirmImport(): void
    {
        if ($this->importedStudents === null || $this->importedStudents === []) {
            $this->importedStudents = null;
            Flux::modal('import-preview')->close();

            return;
        }

        (new StudentsImport((string) ($this->defaultImportPassword ?? 'student123')))->persist($this->importedStudents);

        $this->importedStudents = null;
        $this->editingImportedIndex = null;
        $this->resetPage();
        unset($this->students);

        Flux::modal('import-preview')->close();
        Flux::toast(variant: 'success', text: __('Students imported successfully.'));
    }

    public function cancelImport(): void
    {
        $this->importedStudents = null;
        $this->editingImportedIndex = null;
        $this->file = null;

        Flux::modal('import-preview')->close();
        Flux::toast(variant: 'warning', text: __('Import cancelled.'));
    }

    private function resetForNewStudent(): void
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
        $this->section = '';
    }

    public function edit(int $studentId): void
    {
        $student = Student::query()->with('user')->findOrFail($studentId);

        $this->resetValidation();
        $this->editingId = $student->id;
        $this->name = $student->user->name;
        $this->email = $student->email ?? $student->user->email;
        $this->password = '';
        $this->student_no = $student->student_no;
        $this->department_id = $student->department_id;
        $this->program = (string) $student->program;
        $this->year_level = $student->year_level;
        $this->section = $student->section ?? '';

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
            'section' => ['nullable', 'string', 'max:60'],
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
                    'section' => $validated['section'] !== '' ? $validated['section'] : null,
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
                'section' => $validated['section'] !== '' ? $validated['section'] : null,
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

    public function editImportedStudent(int $index): void
    {
        $row = $this->importedStudents[$index] ?? null;

        if ($row === null) {
            return;
        }

        $this->resetErrorBag();
        $this->editingImportedIndex = $index;
        $this->importedName = (string) ($row['name'] ?? '');
        $this->importedEmail = (string) ($row['email'] ?? '');
        $this->importedPassword = ! empty($row['password']) ? (string) $row['password'] : '';
        $this->importedStudentNo = (string) ($row['student_no'] ?? '');
        $departmentId = $row['department_id'] ?? null;
        $this->importedDepartmentId = $departmentId === null || $departmentId === '' ? null : (int) $departmentId;
        $this->importedProgram = (string) ($row['program'] ?? '');
        $this->importedYearLevel = isset($row['year_level']) && $row['year_level'] !== null ? (int) $row['year_level'] : null;
        $this->importedSection = (string) ($row['section'] ?? '');

        Flux::modal('imported-student-form')->show();
    }

    public function saveImportedStudent(): void
    {
        $index = $this->editingImportedIndex;

        if ($index === null || ! isset($this->importedStudents[$index])) {
            Flux::modal('imported-student-form')->close();

            return;
        }

        $validated = $this->validate([
            'importedName' => ['required', 'string', 'max:255'],
            'importedEmail' => ['required', 'string', 'email', 'max:255'],
            'importedPassword' => ['nullable', 'string', 'min:8'],
            'importedStudentNo' => ['required', 'string', 'max:30'],
            'importedDepartmentId' => ['nullable', 'integer', 'exists:departments,id'],
            'importedProgram' => ['nullable', 'string', 'max:120'],
            'importedYearLevel' => ['nullable', 'integer', 'between:1,6'],
            'importedSection' => ['nullable', 'string', 'max:60'],
        ]);

        $departmentCode = null;

        if (! empty($validated['importedDepartmentId'] ?? null)) {
            $departmentCode = Department::query()->find((int) $validated['importedDepartmentId'])?->code;
        } else {
            // Keep the department derived from the program when no department
            // was picked explicitly.
            $departmentCode = Department::codeForProgram($validated['importedProgram'] ?? null);
        }

        $this->importedStudents[$index] = array_merge($this->importedStudents[$index], [
            'name' => $validated['importedName'],
            'email' => $validated['importedEmail'],
            'password' => ($validated['importedPassword'] ?? '') !== '' ? $validated['importedPassword'] : ($this->importedStudents[$index]['password'] ?? null),
            'student_no' => $validated['importedStudentNo'],
            'department_id' => $validated['importedDepartmentId'] ?? null,
            'department_code' => $departmentCode,
            'program' => ($validated['importedProgram'] ?? '') !== '' ? $validated['importedProgram'] : null,
            'year_level' => $validated['importedYearLevel'] ?? null,
            'section' => $validated['importedSection'] !== '' ? $validated['importedSection'] : null,
        ]);

        $this->editingImportedIndex = null;
        Flux::modal('imported-student-form')->close();
        Flux::toast(variant: 'success', text: __('Student updated.'));
    }

    public function deactivateImportedStudent(int $index): void
    {
        if (! isset($this->importedStudents[$index])) {
            return;
        }

        $this->importedStudents[$index]['is_active'] = ! ($this->importedStudents[$index]['is_active'] ?? true);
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

            <flux:button variant="outline" icon="inbox" wire:click="importModal">
                {{ __('Import Excel/CSV') }}
            </flux:button>

            <flux:button variant="primary" icon="plus" wire:click="create">
                {{ __('Add student') }}
            </flux:button>
        </div>
    </div>

    <flux:table :paginate="$this->students">
        <flux:table.columns>
            <flux:table.column>{{ __('Student no.') }}</flux:table.column>
            <flux:table.column>{{ __('Name') }}</flux:table.column>
            <flux:table.column>{{ __('Department') }}</flux:table.column>
            <flux:table.column>{{ __('Program') }}</flux:table.column>
            <flux:table.column>{{ __('Section') }}</flux:table.column>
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
                            <flux:text size="sm">{{ $student->email ?? $student->user->email }}</flux:text>
                        </div>
                    </flux:table.cell>
                    <flux:table.cell>{{ $student->department?->code ?? '—' }}</flux:table.cell>
                    <flux:table.cell>{{ $student->program ?? '—' }}</flux:table.cell>
                    <flux:table.cell>{{ $student->section ?? '—' }}</flux:table.cell>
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

    <flux:modal name="import-form" class="w-[calc(100vw-2rem)] max-w-[32rem] md:w-[32rem]">
        <form wire:submit="import" class="space-y-6">
            <div>
                <flux:heading size="lg">{{ __('Import students') }}</flux:heading>
                <flux:subheading>{{ __('Upload an Excel or CSV file with student records. Student numbers are padded to at least 3 digits (4 becomes 004), the department comes from the program (SHS-* is Senior High, BS/ACT/BTVTED/DHRT/DHT/DIT/DMAT are College) and each email is built from the name (Miguel Piano becomes miguelpiano@example.com). Rows without an ID number get a temporary IMPORTED number — fix them in the preview before confirming.') }}</flux:subheading>
            </div>

            <div>
                <flux:label>{{ __('File') }}</flux:label>
                {{-- Plain input (not flux:input type="file"): the Flux file stub wraps the real input in a wire:ignore div, so Livewire never sees the chosen file and import() reports "file is required" even though the temp upload succeeded. This mirrors the working certificate-settings page. --}}
                <input type="file" wire:model="file" accept=".xlsx,.csv,.xls" class="mt-2 block w-full max-w-full text-sm text-zinc-600 file:me-3 file:rounded-md file:border-0 file:bg-zinc-100 file:px-3 file:py-1.5 file:text-sm file:font-medium dark:text-zinc-300 dark:file:bg-zinc-700 dark:file:text-zinc-100">
                <flux:text size="sm" class="mt-1">{{ __('Excel (.xlsx, .xls) or CSV, maximum 10 MB.') }}</flux:text>
                <span wire:loading wire:target="file" class="text-sm text-zinc-500">{{ __('Uploading…') }}</span>
                @error('file')
                    <flux:text size="sm" class="mt-1 text-red-600">{{ $message }}</flux:text>
                @enderror
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model="defaultImportPassword" :label="__('Default password')" type="password" required />
                <flux:input wire:model="defaultImportPasswordConfirmation" :label="__('Confirm password')" type="password" required />
            </div>

            <div class="flex flex-wrap justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost" class="w-full sm:w-auto">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button variant="primary" type="submit" class="w-full sm:w-auto">{{ __('Import') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    @if ($this->importedStudents !== null)
        <flux:modal name="import-preview" class="w-[calc(100vw-2rem)] max-w-[48rem] md:w-[48rem]">
            <form wire:submit="confirmImport" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Preview imported students') }}</flux:heading>
                    <flux:subheading>{{ __('Review the imported students before finalizing. You can edit changes below.') }}</flux:subheading>
                </div>

                <div class="max-h-[60vh] overflow-auto rounded border">
                    <table class="min-w-full divide-y divide-gray-200 sm:min-w-[36rem]">
                        <thead>
                            <tr class="bg-gray-50 dark:bg-zinc-800">
                                <th class="px-4 py-2 text-left text-xs font-medium uppercase tracking-wider">{{ __('Student no.') }}</th>
                                <th class="px-4 py-2 text-left text-xs font-medium uppercase tracking-wider">{{ __('Name') }}</th>
                                <th class="px-4 py-2 text-left text-xs font-medium uppercase tracking-wider">{{ __('Email') }}</th>
                                <th class="px-4 py-2 text-left text-xs font-medium uppercase tracking-wider">{{ __('Department') }}</th>
                                <th class="px-4 py-2 text-left text-xs font-medium uppercase tracking-wider">{{ __('Program') }}</th>
                                <th class="px-4 py-2 text-left text-xs font-medium uppercase tracking-wider">{{ __('Section') }}</th>
                                <th class="px-4 py-2 text-left text-xs font-medium uppercase tracking-wider">{{ __('Status') }}</th>
                                <th class="px-4 py-2 text-left text-xs font-medium uppercase tracking-wider">{{ __('Action') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                            @forelse ($this->importedStudents as $index => $student)
                                <tr class="hover:bg-gray-50 dark:hover:bg-white/5">
                                    <td class="px-4 py-2">{{ $student['student_no'] }}</td>
                                    <td class="px-4 py-2">{{ $student['name'] }}</td>
                                    <td class="px-4 py-2 break-all">{{ $student['email'] ?? '—' }}</td>
                                    <td class="px-4 py-2">{{ $student['department_code'] ?? '—' }}</td>
                                    <td class="px-4 py-2">{{ $student['program'] ?? '—' }}</td>
                                    <td class="px-4 py-2">{{ $student['section'] ?? '—' }}</td>
                                    <td class="px-4 py-2">
                                        <flux:badge :color="($student['is_active'] ?? true) ? 'green' : 'red'" size="sm">
                                            {{ ($student['is_active'] ?? true) ? __('Active') : __('Inactive') }}
                                        </flux:badge>
                                    </td>
                                    <td class="px-4 py-2">
                                        <div class="flex flex-wrap gap-1">
                                            <flux:button size="sm" variant="ghost" icon="pencil-square" wire:click="editImportedStudent({{ $index }})">
                                                {{ __('Edit') }}
                                            </flux:button>

                                            <flux:button size="sm" variant="danger" wire:click="deactivateImportedStudent({{ $index }})">
                                                {{ ($student['is_active'] ?? true) ? __('Deactivate') : __('Activate') }}
                                            </flux:button>
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="7" class="px-4 py-2 text-center text-gray-500">{{ __('No students imported.') }}</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <div class="flex flex-wrap justify-end gap-2">
                    <flux:button variant="ghost" wire:click="cancelImport" class="w-full sm:w-auto">{{ __('Cancel') }}</flux:button>

                    <flux:button variant="primary" type="submit" class="w-full sm:w-auto">{{ __('Confirm import') }}</flux:button>
                </div>
            </form>
        </flux:modal>
    @endif

    <flux:modal name="imported-student-form" class="w-[calc(100vw-2rem)] max-w-[32rem] md:w-[32rem]">
        <form wire:submit="saveImportedStudent" class="space-y-6">
            <div>
                <flux:heading size="lg">
                    {{ $editingImportedIndex === null ? __('New student') : __('Edit imported student') }}
                </flux:heading>
                <flux:subheading>{{ __('Edit student details before finalizing import.') }}</flux:subheading>
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model="importedName" :label="__('Full name')" type="text" required />
                <flux:input wire:model="importedEmail" :label="__('Email')" type="email" required />
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model="importedStudentNo" :label="__('Student number')" type="text" required maxlength="30" />

                <flux:input
                    wire:model="importedPassword"
                    :label="__('Password')"
                    type="password"
                    :description="$editingImportedIndex === null ? __('At least 8 characters.') : __('Leave blank to keep the current password.')"
                />
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <flux:select wire:model="importedDepartmentId" :label="__('Department')" :placeholder="__('No department')">
                    <flux:select.option value="">{{ __('No department') }}</flux:select.option>

                    @foreach ($this->departments as $department)
                        <flux:select.option :value="$department->id">
                            {{ $department->code }} — {{ $department->name }}
                        </flux:select.option>
                    @endforeach
                </flux:select>

                <flux:input wire:model="importedProgram" :label="__('Program')" type="text" placeholder="BSIT" maxlength="120" />
            </div>

            <flux:input wire:model="importedYearLevel" :label="__('Year level')" type="number" min="1" max="6" />

            <flux:input wire:model="importedSection" :label="__('Section')" type="text" placeholder="1A / ABM1-1 / STEM-2" maxlength="60" />

            <div class="flex flex-wrap justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost" class="w-full sm:w-auto">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button variant="primary" type="submit" class="w-full sm:w-auto">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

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

            <flux:input wire:model="section" :label="__('Section')" type="text" placeholder="1A / ABM1-1 / STEM-2" maxlength="60" />

            <div class="flex justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button variant="primary" type="submit">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
