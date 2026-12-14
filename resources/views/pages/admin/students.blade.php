<?php

use App\Enums\UserRole;
use App\Exports\StudentsImport;
use App\Models\AcademicYear;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Division;
use App\Models\Program;
use App\Models\Section;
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

    public ?int $division_id = null;

    public ?int $department_id = null;

    public ?int $program_id = null;

    public ?int $section_id = null;

    public ?int $academic_year_id = null;

    public string $program = '';

    public string $section = '';

    public ?int $year_level = null;

    public ?string $qr_token = null;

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
            ->with(['user', 'department', 'division', 'programRelation', 'sectionRelation', 'academicYear'])
            ->when($this->search !== '', function ($query): void {
                $term = '%'.$this->search.'%';

                $query->where('student_no', 'like', $term)
                    ->orWhere('qr_token', 'like', $term)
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

    public function updatedDivisionId(): void
    {
        $this->department_id = null;
        $this->program_id = null;
        $this->section_id = null;
        unset($this->departments, $this->programs, $this->sections);
    }

    public function updatedProgramId(): void
    {
        $this->section_id = null;

        $program = $this->program_id ? Program::query()->find($this->program_id) : null;
        if ($program) {
            $this->division_id = $program->division_id;
            $this->department_id = $program->department_id ?? $this->department_id;
            $this->program = $program->code;
        }

        unset($this->sections);
    }

    public function updatedSectionId(): void
    {
        $section = $this->section_id ? Section::query()->find($this->section_id) : null;
        if ($section) {
            $this->year_level = $section->year_level;
            $this->section = $section->name;
            $this->academic_year_id = $section->academic_year_id ?? $this->academic_year_id;
            $this->program_id = $section->program_id;
        }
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

    /**
     * @return Collection<int, Program>
     */
    #[Computed]
    public function programs(): Collection
    {
        return Program::query()
            ->when($this->division_id !== null, fn ($query) => $query->where('division_id', $this->division_id))
            ->where('is_active', true)
            ->orderBy('code')
            ->get();
    }

    /**
     * @return Collection<int, Section>
     */
    #[Computed]
    public function sections(): Collection
    {
        return Section::query()
            ->when($this->program_id !== null, fn ($query) => $query->where('program_id', $this->program_id))
            ->where('is_active', true)
            ->orderBy('year_level')
            ->orderBy('name')
            ->get();
    }

    /**
     * @return Collection<int, AcademicYear>
     */
    #[Computed]
    public function academicYears(): Collection
    {
        return AcademicYear::query()->orderByDesc('name')->orderBy('semester')->get();
    }

    /**
     * Active students grouped by program, year level and section for the
     * total-students card above the table (``BSIS - 1A`` => count), split
     * into senior high and college. Students without a program still show
     * in the table below but have no group to count into.
     *
     * @return array{shs: array<int, array{label: string, total: int}>, college: array<int, array{label: string, total: int}>, shs_total: int, college_total: int, total: int}
     */
    #[Computed]
    public function enrollmentStats(): array
    {
        $groups = Student::query()
            ->whereHas('user', fn ($query) => $query->where('is_active', true))
            ->whereNotNull('program')
            ->where('program', '!=', '')
            ->where('program', '!=', 'N/A')
            ->select('program', 'year_level', 'section')
            ->selectRaw('COUNT(*) as total')
            ->groupBy('program', 'year_level', 'section')
            ->orderByRaw("case when upper(students.program) like 'SHS-%' then 1 else 0 end")
            ->orderBy('program')
            ->orderBy('year_level')
            ->orderBy('section')
            ->get();

        // Merge groups that spell the same label differently (year 1 +
        // section "A" and year 1 + section "1A" are both "BSIS - 1A").
        $rows = [];
        $total = 0;

        foreach ($groups as $group) {
            $label = $this->enrollmentLabel($group->program, $group->year_level, $group->section);
            $rows[$label] = ($rows[$label] ?? 0) + (int) $group->total;
            $total += (int) $group->total;
        }

        $split = collect($rows)->partition(
            fn (int $count, string $label): bool => str_starts_with(strtoupper($label), 'SHS-'),
        );

        $toRows = fn (Collection $items): array => $items
            ->map(fn (int $count, string $label): array => ['label' => $label, 'total' => $count])
            ->values()->all();

        return [
            'shs' => $toRows($split[0]),
            'college' => $toRows($split[1]),
            'shs_total' => (int) $split[0]->sum(),
            'college_total' => (int) $split[1]->sum(),
            'total' => $total,
        ];
    }

    /**
     * One stats-card label from whatever the row carries:
     * ``BSIS-1A`` (program and section joined with a dash, no spaces)
     * for both college and SHS, e.g. ``BSIS-2``, ``DHT-1C``,
     * ``SHS-HUMSS-G11 Amiable``. The year level only fills in the
     * section when the section is a bare letter (``A`` under year 1)
     * or when no section was stored at all.
     */
    private function enrollmentLabel(?string $program, ?int $yearLevel, ?string $section): string
    {
        $program = strtoupper(trim((string) $program));
        $section = trim((string) $section);

        // SHS sections already spell out the grade level (``G11 Amiable``),
        // so every SHS row reads as its own section, not a strand total.
        if (str_starts_with($program, 'SHS-')) {
            return $section === '' ? $program : "{$program}-{$section}";
        }

        if ($section === '') {
            return $yearLevel === null ? $program : "{$program}-{$yearLevel}";
        }

        $tail = $section;

        if ($yearLevel !== null) {
            if (preg_match('/^(\d+)\s*-?\s*(.*)$/', $tail, $m) && (int) $m[1] === $yearLevel) {
                // section already starts with the year: "1A" / "1-A" / "1"
                $tail = $yearLevel.$m[2];
            } elseif (preg_match('/^[A-Za-z]{1,3}$/', $tail)) {
                // bare section letter: "A" under year 1
                $tail = $yearLevel.$tail;
            } else {
                // section already carries its year ("2-Irreg"): keep as-is
                $tail = $section;
            }
        }

        return "{$program}-{$tail}";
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
        unset($this->students, $this->enrollmentStats);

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
        $this->division_id = null;
        $this->department_id = null;
        $this->program_id = null;
        $this->section_id = null;
        $this->academic_year_id = null;
        $this->program = '';
        $this->year_level = null;
        $this->section = '';
        $this->qr_token = null;
        unset($this->departments, $this->programs, $this->sections);
    }

    public function edit(int $studentId): void
    {
        $student = Student::query()->with(['user', 'sectionRelation'])->findOrFail($studentId);

        $this->resetValidation();
        $this->editingId = $student->id;
        $this->name = $student->user->name;
        $this->email = $student->email ?? $student->user->email;
        $this->password = '';
        $this->student_no = $student->student_no;
        $this->division_id = $student->division_id;
        $this->department_id = $student->department_id;
        $this->program_id = $student->program_id;
        $this->section_id = $student->section_id;
        $this->academic_year_id = $student->academic_year_id;
        $this->program = (string) ($student->program ?? $student->programRelation?->code ?? '');
        $this->year_level = $student->year_level;
        $this->section = (string) ($student->section ?? $student->sectionRelation?->name ?? '');
        $this->qr_token = $student->qr_token;
        unset($this->departments, $this->programs, $this->sections);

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
            'division_id' => ['nullable', 'integer', 'exists:divisions,id'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'program_id' => ['nullable', 'integer', 'exists:programs,id'],
            'section_id' => ['nullable', 'integer', 'exists:sections,id'],
            'academic_year_id' => ['nullable', 'integer', 'exists:academic_years,id'],
            'program' => ['nullable', 'string', 'max:120'],
            'year_level' => ['nullable', 'integer', 'between:1,12'],
            'section' => ['nullable', 'string', 'max:60'],
        ]);

        $programModel = ! empty($validated['program_id']) ? Program::query()->find($validated['program_id']) : null;
        $sectionModel = ! empty($validated['section_id']) ? Section::query()->find($validated['section_id']) : null;

        $validated['division_id'] = $validated['division_id'] ?? $programModel?->division_id;
        $validated['department_id'] = $validated['department_id'] ?? $programModel?->department_id;
        $validated['program'] = ($validated['program'] ?? '') !== '' ? $validated['program'] : $programModel?->code;
        $validated['year_level'] = $validated['year_level'] ?? $sectionModel?->year_level;
        $validated['section'] = ($validated['section'] ?? '') !== '' ? $validated['section'] : $sectionModel?->name;
        $validated['academic_year_id'] = $validated['academic_year_id'] ?? $sectionModel?->academic_year_id;

        DB::transaction(function () use ($validated, $student): void {
            $studentData = [
                'student_no' => $validated['student_no'],
                'division_id' => $validated['division_id'] ?? null,
                'department_id' => $validated['department_id'] ?? null,
                'program_id' => $validated['program_id'] ?? null,
                'section_id' => $validated['section_id'] ?? null,
                'academic_year_id' => $validated['academic_year_id'] ?? null,
                'program' => $validated['program'] ?? null,
                'year_level' => $validated['year_level'] ?? null,
                'section' => $validated['section'] ?? null,
            ];

            if ($student !== null) {
                $student->user->update([
                    'name' => $validated['name'],
                    'email' => $validated['email'],
                ]);

                if (($validated['password'] ?? '') !== '') {
                    $student->user->update(['password' => $validated['password']]);
                }

                $student->update($studentData);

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

            $created = Student::query()->create($studentData + [
                'user_id' => $user->id,
            ]);

            AuditLog::record('student.created', "Created student {$created->student_no}.", $created);
        });

        unset($this->students, $this->enrollmentStats);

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

        unset($this->students, $this->enrollmentStats);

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
            'importedYearLevel' => ['nullable', 'integer', 'between:1,12'],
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

        <div class="flex flex-wrap items-end gap-3">
            <flux:input wire:model.live.debounce.300ms="search" icon="magnifying-glass" :placeholder="__('Search name, email, or student no.')" class="w-full sm:w-64" />

            <flux:button variant="ghost" icon="printer" :href="route('admin.students.qr-print')" wire:navigate>
                {{ __('Print QR IDs') }}
            </flux:button>

            <flux:button variant="outline" icon="inbox" wire:click="importModal">
                {{ __('Import Excel/CSV') }}
            </flux:button>

            <flux:button variant="primary" icon="plus" wire:click="create">
                {{ __('Add student') }}
            </flux:button>
        </div>
    </div>

    <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700 sm:p-5">
        <div>
            <flux:heading level="2">{{ __('Total students') }}</flux:heading>
            <flux:subheading>{{ __('Active students by program, year level, and section. SHS is listed per section (e.g. SHS-ABM-G11 Adoration -BE).') }}</flux:subheading>
        </div>

        <div class="mt-5 grid gap-8 md:grid-cols-2 md:gap-0">
            <div class="flex h-full flex-col md:pe-8">
                <h3 class="text-xs font-semibold tracking-wide text-zinc-500 uppercase dark:text-zinc-400">{{ __('Senior High School') }}</h3>

                <div class="mt-3 h-64 overflow-y-auto pe-1 sm:h-80">
                    @forelse ($this->enrollmentStats['shs'] as $row)
                        <div class="flex items-baseline justify-between gap-4 border-b border-zinc-100 px-1 py-2.5 last:border-0 dark:border-white/10" wire:key="total-shs-{{ $row['label'] }}">
                            <span class="min-w-0 truncate text-sm font-medium text-zinc-700 dark:text-zinc-200">{{ $row['label'] }}</span>
                            <span class="w-14 shrink-0 text-end text-sm font-semibold text-zinc-900 tabular-nums dark:text-white">{{ $row['total'] }}</span>
                        </div>
                    @empty
                        <flux:text size="sm" class="py-2 text-zinc-500">{{ __('No senior high students yet.') }}</flux:text>
                    @endforelse
                </div>

                <div class="mt-auto pt-3">
                    <div class="flex items-baseline justify-between gap-4 border-t border-zinc-200 px-1 pt-3 dark:border-zinc-700">
                        <span class="text-sm font-semibold text-zinc-700 dark:text-zinc-200">{{ __('Total SHS') }}</span>
                        <span class="w-14 shrink-0 text-end text-sm font-semibold text-zinc-900 tabular-nums dark:text-white">{{ $this->enrollmentStats['shs_total'] }}</span>
                    </div>
                </div>
            </div>

            <div class="flex h-full flex-col md:border-s md:border-zinc-200 md:ps-8 md:dark:border-zinc-700">
                <h3 class="text-xs font-semibold tracking-wide text-zinc-500 uppercase dark:text-zinc-400">{{ __('College') }}</h3>

                <div class="mt-3 h-64 overflow-y-auto pe-1 sm:h-80">
                    @forelse ($this->enrollmentStats['college'] as $row)
                        <div class="flex items-baseline justify-between gap-4 border-b border-zinc-100 px-1 py-2.5 last:border-0 dark:border-white/10" wire:key="total-college-{{ $row['label'] }}">
                            <span class="min-w-0 truncate text-sm font-medium text-zinc-700 dark:text-zinc-200">{{ $row['label'] }}</span>
                            <span class="w-14 shrink-0 text-end text-sm font-semibold text-zinc-900 tabular-nums dark:text-white">{{ $row['total'] }}</span>
                        </div>
                    @empty
                        <flux:text size="sm" class="py-2 text-zinc-500">{{ __('No college students yet.') }}</flux:text>
                    @endforelse
                </div>

                <div class="mt-auto pt-3">
                    <div class="flex items-baseline justify-between gap-4 border-t border-zinc-200 px-1 pt-3 dark:border-zinc-700">
                        <span class="text-sm font-semibold text-zinc-700 dark:text-zinc-200">{{ __('Total College') }}</span>
                        <span class="w-14 shrink-0 text-end text-sm font-semibold text-zinc-900 tabular-nums dark:text-white">{{ $this->enrollmentStats['college_total'] }}</span>
                    </div>
                </div>
            </div>
        </div>

        
    </div>

    <flux:table :paginate="$this->students">
        <flux:table.columns>
            <flux:table.column>{{ __('Student no.') }}</flux:table.column>
            <flux:table.column>{{ __('Name') }}</flux:table.column>
            <flux:table.column>{{ __('Division') }}</flux:table.column>
            <flux:table.column>{{ __('Program / Strand') }}</flux:table.column>
            <flux:table.column>{{ __('Section') }}</flux:table.column>
            <flux:table.column>{{ __('QR') }}</flux:table.column>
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
                    <flux:table.cell>{{ $student->division?->code ?? $student->department?->code ?? '—' }}</flux:table.cell>
                    <flux:table.cell>{{ $student->programRelation?->code ?? $student->program ?? '—' }}</flux:table.cell>
                    <flux:table.cell>{{ $student->sectionRelation?->label() ?? $student->section ?? '—' }}</flux:table.cell>
                    <flux:table.cell>
                        @if ($student->qr_token)
                            <flux:badge color="zinc" size="sm">{{ __('Ready') }}</flux:badge>
                        @else
                            <flux:badge color="amber" size="sm">{{ __('Missing') }}</flux:badge>
                        @endif
                    </flux:table.cell>
                    <flux:table.cell>
                        <flux:badge :color="$student->user->is_active ? 'green' : 'red'" size="sm">
                            {{ $student->user->is_active ? __('Active') : __('Inactive') }}
                        </flux:badge>
                    </flux:table.cell>
                    <flux:table.cell class="text-end">
                        <div class="flex flex-wrap justify-end gap-1">
                            <flux:button size="sm" variant="ghost" icon="clock" :href="route('admin.students.attendance', $student)" wire:navigate>
                                {{ __('Attendance') }}
                            </flux:button>

                            <flux:button size="sm" variant="ghost" icon="qr-code" :href="route('admin.students.qr', $student)" wire:navigate>
                                {{ __('QR ID') }}
                            </flux:button>

                            <flux:button size="sm" variant="ghost" icon="pencil-square" wire:click="edit({{ $student->id }})">
                                {{ __('Edit') }}
                            </flux:button>

                            <flux:button size="sm" variant="ghost" wire:click="toggleActive({{ $student->id }})">
                                {{ $student->user->is_active ? __('Deactivate') : __('Activate') }}
                            </flux:button>
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="8">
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

            <flux:input wire:model="importedYearLevel" :label="__('Year / Grade level')" type="number" min="1" max="12" />

            <flux:input wire:model="importedSection" :label="__('Section')" type="text" placeholder="1A / ABM1-1 / STEM-2" maxlength="60" />

            <div class="flex flex-wrap justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost" class="w-full sm:w-auto">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button variant="primary" type="submit" class="w-full sm:w-auto">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>

    <flux:modal name="student-form" class="w-[calc(100vw-2rem)] max-w-[40rem] md:w-[40rem]">
        <form wire:submit="save" class="space-y-6">
            <div>
                <flux:heading size="lg">
                    {{ $editingId === null ? __('New student') : __('Edit student') }}
                </flux:heading>
                <flux:subheading>{{ __('The account is created with the student role. A permanent QR token is generated for attendance scanning.') }}</flux:subheading>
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
                <flux:select wire:model.live="division_id" :label="__('Division')" :placeholder="__('No division')">
                    <flux:select.option value="">{{ __('No division') }}</flux:select.option>
                    @foreach ($this->divisions as $division)
                        <flux:select.option :value="$division->id">{{ $division->code }} — {{ $division->name }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:select wire:model="department_id" :label="__('Department')" :placeholder="__('No department')">
                    <flux:select.option value="">{{ __('No department') }}</flux:select.option>
                    @foreach ($this->departments as $department)
                        <flux:select.option :value="$department->id">{{ $department->code }} — {{ $department->name }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <flux:select wire:model.live="program_id" :label="__('Program / Strand')" :placeholder="__('No program/strand')">
                    <flux:select.option value="">{{ __('No program/strand') }}</flux:select.option>
                    @foreach ($this->programs as $programOption)
                        <flux:select.option :value="$programOption->id">{{ $programOption->code }} — {{ $programOption->name }}</flux:select.option>
                    @endforeach
                </flux:select>

                <flux:select wire:model="academic_year_id" :label="__('Academic year')" :placeholder="__('No academic year')">
                    <flux:select.option value="">{{ __('No academic year') }}</flux:select.option>
                    @foreach ($this->academicYears as $year)
                        <flux:select.option :value="$year->id">{{ $year->label() }}</flux:select.option>
                    @endforeach
                </flux:select>
            </div>

            <div class="grid gap-4 sm:grid-cols-3">
                <flux:input wire:model="year_level" :label="__('Year / Grade')" type="number" min="1" max="12" />
                <flux:select wire:model.live="section_id" :label="__('Section (from list)')" :placeholder="__('No section')">
                    <flux:select.option value="">{{ __('No section') }}</flux:select.option>
                    @foreach ($this->sections as $sectionOption)
                        <flux:select.option :value="$sectionOption->id">{{ $sectionOption->year_level }}-{{ $sectionOption->name }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:input wire:model="section" :label="__('Section name')" type="text" placeholder="1A / G11 Amiable" maxlength="60" />
            </div>

            <flux:input wire:model="program" :label="__('Program/Strand code (fallback)')" type="text" placeholder="BSIT / ABM" maxlength="120" />

            @if ($editingId !== null)
                <flux:input :value="$qr_token ?? __('Will be generated on save')" :label="__('Permanent QR token')" type="text" readonly />
            @endif

            <div class="flex flex-wrap justify-end gap-2">
                <flux:modal.close>
                    <flux:button variant="ghost" class="w-full sm:w-auto">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>

                <flux:button variant="primary" type="submit" class="w-full sm:w-auto">{{ __('Save') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
