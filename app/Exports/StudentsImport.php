<?php

namespace App\Exports;

use App\Enums\UserRole;
use App\Models\Department;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Concerns\Importable;
use Maatwebsite\Excel\Concerns\ToCollection;

/**
 * Parses student rows WITHOUT writing to the database (preview first).
 *
 * Supported layouts (header row may appear anywhere, and may repeat —
 * the Masterlist has ~14 blocks with their own header row):
 *  - Original: student_no, name, email, department, program, year_level
 *  - Masterlist: ID Number, Last Name, First Name, Middle Name, Course
 *    (no email column; many rows have no ID Number)
 *
 * Missing student_no gets a temporary IMPORTED-#### number and missing
 * email gets a temporary @students.local placeholder; both are editable
 * in the preview before confirming.
 */
class StudentsImport implements ToCollection
{
    use Importable;

    /*     * @var array<int, array{student_no: string, name: string, email: string, department_id: int|null, department_code: string|null, program: string|null, year_level: int|null, section: string|null, is_active: bool, password: string|null}>
     */
    public array $parsedRows = [];

    public function __construct(
        public string $defaultPassword = 'student123',
    ) {}

    private const ALIASES = [
        'student_no' => ['studentno', 'idnumber', 'idno', 'id', 'studentid', 'studentidno'],
        'name' => ['name', 'fullname', 'studentname'],
        'last_name' => ['lastname', 'surname'],
        'first_name' => ['firstname', 'first'],
        'middle_name' => ['middlename', 'middle', 'middleinitial'],
        'email' => ['email', 'emailaddress', 'mail'],
        'department' => ['department', 'dept', 'college'],
        'program' => ['program', 'course', 'degree'],
        'year_level' => ['yearlevel', 'year', 'yrlevel'],
        'section' => ['sectionclass', 'section', 'strands', 'track', 'strand'],
    ];

    public function collection(Collection $rows): Collection
    {
        $parsed = $this->parseSheet($rows);

        // A workbook can hold many sheets and every sheet runs this method.
        // Keep the sheet that parsed the most rows; otherwise the last
        // (often hidden) sheet wiped the real student sheet.
        if (count($parsed) > count($this->parsedRows)) {
            $this->parsedRows = $parsed;
        }

        return collect($parsed);
    }

    /**
     * @return array<int, array{student_no: string, name: string, email: string, department_id: int|null, department_code: string|null, program: string|null, year_level: int|null, section: string|null, is_active: bool, password: string|null}>
     */
    private function parseSheet(Collection $rows): array
    {
        $parsedRows = [];
        $map = null;
        $seenNos = [];
        $seenEmails = [];
        $generated = 0;
        $departments = null;

        foreach ($rows as $row) {
            $cells = $row instanceof Collection ? $row->all() : (array) $row;
            $cells = array_map($this->cellString(...), array_values($cells));

            $detected = $this->detectHeader($cells);
            if ($detected !== null) {
                $map = $detected;

                continue;
            }

            if ($map === null) {
                continue;
            }

            $val = fn (string $key): string => isset($map[$key]) ? ($cells[$map[$key]] ?? '') : '';

            $name = $val('name') !== '' ? $val('name') : $this->buildName($val('first_name'), $val('middle_name'), $val('last_name'));
            if ($name === '') {
                continue;
            }

            $studentNo = $val('student_no');
            if ($studentNo === '') {
                $generated++;
                $studentNo = 'IMPORTED-'.str_pad((string) $generated, 4, '0', STR_PAD_LEFT);
            } elseif (ctype_digit($studentNo)) {
                // School exports carry 4, 5, 7 … — pad so the list reads
                // 004, 005, 007 while 1543 stays 1543.
                $studentNo = str_pad($studentNo, 3, '0', STR_PAD_LEFT);
            }
            $studentNo = $this->uniqueStudentNo($studentNo, $seenNos);

            // Addresses are built from the name (Miguel Piano →
            // miguelpiano@example.com); the file's Email column is ignored
            // because it mostly holds temp or school addresses.
            $email = $this->emailForName($name, $studentNo, $seenEmails);

            $program = $val('program') === '' ? null : $val('program');
            $yearRaw = $val('year_level');
            $yearLevel = is_numeric($yearRaw) ? (int) $yearRaw : null;

            if ($yearLevel === null && $program !== null && preg_match('/^(.+?)\s*-?\s*([1-6])$/', $program, $m) && strlen(trim($m[1])) >= 2) {
                $program = trim($m[1]);
                $yearLevel = (int) $m[2];
            }
            if ($program !== null && mb_strlen($program) > 120) {
                $program = mb_substr($program, 0, 120);
            }

            $department = null;
            $deptName = $val('department');
            if ($deptName !== '') {
                $departments ??= $this->departmentIndex();
                $department = $departments[strtolower($deptName)] ?? $departments[strtoupper($deptName)] ?? null;
            }

            // No department column in the file: derive it from the program so
            // the preview already shows College / SHS.
            $departmentCode = $department?->code ?? Department::codeForProgram($program);

            $section = $val('section') === '' ? null : $val('section');

            $parsedRows[] = [
                'student_no' => $studentNo,
                'name' => mb_substr($name, 0, 255),
                'email' => $email,
                'department_id' => $department?->id,
                'department_code' => $departmentCode,
                'program' => $program,
                'year_level' => $yearLevel !== null && $yearLevel >= 1 && $yearLevel <= 6 ? $yearLevel : null,
                'section' => $section,
                'is_active' => true,
                'password' => null,
            ];
        }

        return $parsedRows;
    }

    /** @return array<string, int>|null column index per field, when $cells is a header row */
    private function detectHeader(array $cells): ?array
    {
        $map = [];
        foreach ($cells as $i => $cell) {
            $norm = preg_replace('/[^a-z0-9]/', '', strtolower($cell)) ?? '';
            if ($norm === '') {
                continue;
            }
            foreach (self::ALIASES as $field => $aliases) {
                // ponytail: 'Section / Class' (normalizes to sectionclass) must win over 'Section' — in Masterlist layouts col B 'Section' holds dates on data rows, so let a later sectionclass column overwrite an earlier section one.
                $isSectionClass = $field === 'section' && $norm === 'sectionclass';
                if (in_array($norm, $aliases, true) && (! isset($map[$field]) || $isSectionClass)) {
                    $map[$field] = $i;
                    break;
                }
            }
        }

        $hasIdentity = isset($map['student_no']) || isset($map['name']) || isset($map['last_name']) || isset($map['first_name']);

        return $hasIdentity && count($map) >= 2 ? $map : null;
    }

    private function buildName(string $first, string $middle, string $last): string
    {
        $initial = '';
        if ($middle !== '' && preg_match('/^\p{L}/u', $middle, $m)) {
            $initial = mb_strtoupper($m[0]).'.';
        }

        return trim(implode(' ', array_filter([$first, $initial, $last])));
    }

    /** @param array<string, bool> $seen */
    private function uniqueStudentNo(string $base, array &$seen): string
    {
        $base = mb_substr($base, 0, 30);
        $candidate = $base;
        $n = 1;
        while (isset($seen[$candidate])) {
            $n++;
            $suffix = '-'.$n;
            $candidate = mb_substr($base, 0, 30 - strlen($suffix)).$suffix;
        }
        $seen[$candidate] = true;

        return $candidate;
    }

    /** @var array<string, int>|null email => user id, read once per import */
    private ?array $emailOwners = null;

    /** @var array<string, int>|null student_no => user id, read once per import */
    private ?array $studentOwners = null;

    /**
     * Address built from the student's name: "Miguel Piano" becomes
     * miguelpiano@example.com. A numeric suffix keeps it unique when two
     * students resolve to the same name; a student keeps their address when
     * it is already the one we would generate, so re-imports stay stable.
     *
     * @param  array<string, bool>  $seen
     */
    private function emailForName(string $name, string $studentNo, array &$seen): string
    {
        $this->loadEmailOwners();

        $local = $this->emailLocalPart($name);
        $ownerId = $this->studentOwners[$studentNo]
            ?? (ctype_digit($studentNo) ? ($this->studentOwners[(string) (int) $studentNo] ?? null) : null);

        $candidate = $local.'@example.com';
        $n = 1;
        $owner = $this->emailOwners[$candidate] ?? null;
        while (isset($seen[$candidate]) || ($owner !== null && $owner !== $ownerId)) {
            $n++;
            $candidate = $local.$n.'@example.com';
            $owner = $this->emailOwners[$candidate] ?? null;
        }
        $seen[$candidate] = true;

        return $candidate;
    }

    /** First and last name, letters only: "ANA C. REYES" -> "anareyes". */
    private function emailLocalPart(string $name): string
    {
        $skip = ['ma', 'jr', 'sr', 'ii', 'iii', 'iv'];
        $words = preg_split('/[^a-z0-9]+/', strtolower(Str::ascii($name))) ?: [];
        $words = array_values(array_filter($words, fn (string $word): bool => $word !== '' && ! in_array($word, $skip, true)));

        if ($words === []) {
            return 'student';
        }

        $local = $words[0].(count($words) > 1 ? (string) end($words) : '');

        return substr($local, 0, 40);
    }

    private function loadEmailOwners(): void
    {
        if ($this->emailOwners !== null) {
            return;
        }

        $this->emailOwners = [];
        foreach (User::query()->select('id', 'email')->cursor() as $user) {
            $this->emailOwners[strtolower($user->email)] = $user->id;
        }

        $this->studentOwners = [];
        foreach (Student::query()->select('student_no', 'user_id')->cursor() as $student) {
            $this->studentOwners[$student->student_no] = $student->user_id;
        }
    }

    /** @var array<string, int> */
    private array $departmentIds = [];

    /** Department for a code, creating the College / Senior High row on first use. */
    private function departmentIdFor(?string $code): ?int
    {
        if ($code === null || $code === '') {
            return null;
        }

        return $this->departmentIds[$code] ??= Department::query()->firstOrCreate(
            ['code' => $code],
            ['name' => Department::NAMES[$code] ?? $code],
        )->id;
    }

    /** @return array<string, Department> */
    private function departmentIndex(): array
    {
        $index = [];
        foreach (Department::query()->get() as $department) {
            $index[strtolower($department->name)] = $department;
            $index[strtolower($department->code)] = $department;
            $index[strtoupper($department->code)] = $department;
        }

        return $index;
    }

    private function cellString(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_float($value) && floor($value) === $value) {
            return (string) (int) $value;
        }

        return trim((string) $value);
    }

    /**
     * Persist the (possibly edited) preview rows. Rows marked inactive
     * are skipped. Existing students (same student_no) are updated —
     * except a placeholder email never overwrites a real one.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    public function persist(array $rows): void
    {
        // bcrypt at the default cost takes ~0.25s per hash, so hashing every
        // row of a 700-student Masterlist ran past the 120s request timeout.
        // Imported students share the default password, so hash each distinct
        // password once — the "hashed" cast on User accepts an existing hash.
        $hashes = [];

        DB::transaction(function () use ($rows, &$hashes): void {
            foreach ($rows as $row) {
                if (! ($row['is_active'] ?? true)) {
                    continue;
                }

                $studentNo = trim((string) ($row['student_no'] ?? ''));
                $name = trim((string) ($row['name'] ?? ''));
                $email = trim((string) ($row['email'] ?? ''));
                $departmentId = isset($row['department_id']) && $row['department_id'] !== '' && $row['department_id'] !== null
                    ? (int) $row['department_id']
                    : null;
                $program = isset($row['program']) && trim((string) $row['program']) !== '' ? trim((string) $row['program']) : null;
                $yearLevel = isset($row['year_level']) && is_numeric($row['year_level']) ? (int) $row['year_level'] : null;
                $section = isset($row['section']) && trim((string) $row['section']) !== '' ? trim((string) $row['section']) : null;
                $password = ! empty($row['password']) ? (string) $row['password'] : $this->defaultPassword;

                if ($studentNo === '' || $name === '' || $email === '') {
                    continue;
                }

                $hashedPassword = $hashes[$password] ??= Hash::make($password);

                if ($departmentId === null) {
                    $departmentId = $this->departmentIdFor(
                        (string) ($row['department_code'] ?? '') ?: Department::codeForProgram($program),
                    );
                }

                $student = Student::query()->where('student_no', $studentNo)->first();

                // Earlier imports stored 4 instead of 004: adopt that row so a
                // re-import updates it (and its number) instead of duplicating.
                if ($student === null && ctype_digit($studentNo)) {
                    $student = Student::query()->where('student_no', (string) (int) $studentNo)->first();
                }

                if ($student === null) {
                    $user = User::create([
                        'name' => $name,
                        'email' => $email,
                        'password' => $hashedPassword,
                    ]);
                    $user->role = UserRole::Student;
                    $user->is_active = true;
                    $user->email_verified_at = now();
                    $user->save();

                    Student::create([
                        'user_id' => $user->id,
                        'student_no' => $studentNo,
                        'department_id' => $departmentId,
                        'program' => $program,
                        'year_level' => $yearLevel,
                        'section' => $section,
                    ]);
                } else {
                    $student->user->update([
                        'name' => $name,
                        'email' => $email,
                        'is_active' => true,
                    ]);
                    $student->user->forceFill(['password' => $hashedPassword])->save();
                    $student->update([
                        'student_no' => $studentNo,
                        'department_id' => $departmentId ?? $student->department_id,
                        'program' => $program,
                        'year_level' => $yearLevel,
                        'section' => $section ?? $student->section,
                    ]);
                }
            }
        });
    }
}
