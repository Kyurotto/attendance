<?php

namespace Tests\Feature\Admin;

use App\Enums\UserRole;
use App\Models\Department;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class StudentManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_admins_cannot_view_the_student_page(): void
    {
        $organizer = User::factory()->organizer()->create();

        $this->actingAs($organizer)
            ->get(route('admin.students.index'))
            ->assertForbidden();
    }

    public function test_students_are_paginated_ten_per_page(): void
    {
        $admin = User::factory()->admin()->create();

        foreach (range(1, 11) as $number) {
            Student::factory()->create([
                'student_no' => sprintf('2026-%05d', $number),
                'program' => 'BSIT',
            ]);
        }

        $this->actingAs($admin);

        Livewire::test('pages::admin.students')
            ->assertSee('2026-00001')
            ->assertDontSee('2026-00011')
            ->call('gotoPage', 2)
            ->assertSee('2026-00011')
            ->assertDontSee('2026-00001');
    }

    public function test_students_are_listed_college_first_then_senior_high(): void
    {
        $admin = User::factory()->admin()->create();

        Student::factory()->create(['student_no' => 'SHS-0001', 'program' => 'SHS-HUMSS']);
        Student::factory()->create(['student_no' => 'COL-0001', 'program' => 'BSIS']);
        Student::factory()->create(['student_no' => 'NONE-01', 'program' => 'N/A']);
        Student::factory()->create(['student_no' => 'COL-0002', 'program' => 'DIT']);

        $this->actingAs($admin);

        Livewire::test('pages::admin.students')
            ->assertSeeInOrder(['COL-0001', 'COL-0002', 'SHS-0001', 'NONE-01']);
    }

    public function test_enrollment_stats_count_active_students_by_program_year_and_section(): void
    {
        $admin = User::factory()->admin()->create();

        // Two spellings of the same group: year 1 + section "A" and
        // year 1 + section "1A" both read as "BSIS - 1A".
        Student::factory()->create([
            'student_no' => 'ENR-0001', 'program' => 'BSIS', 'year_level' => 1, 'section' => 'A',
        ]);
        Student::factory()->create([
            'student_no' => 'ENR-0002', 'program' => 'BSIS', 'year_level' => 1, 'section' => '1A',
        ]);
        Student::factory()->create([
            'student_no' => 'ENR-0003', 'program' => 'BSIS', 'year_level' => 4, 'section' => '4',
        ]);
        // SHS sections keep their imported spelling.
        Student::factory()->create([
            'student_no' => 'ENR-0004', 'program' => 'SHS-HUMSS', 'year_level' => null, 'section' => 'G11 Amiable',
        ]);
        // Inactive accounts are not enrollees.
        Student::factory()->create([
            'student_no' => 'ENR-0005', 'program' => 'BSIS', 'year_level' => 1, 'section' => 'A',
            'user_id' => User::factory()->student()->inactive()->create(),
        ]);

        $this->actingAs($admin);

        Livewire::test('pages::admin.students')
            ->assertSee('Total students')
            ->assertSee('Senior High School')
            ->assertSee('College')
            ->assertSee('BSIS-1A')
            ->assertSee('BSIS-4')
            ->assertSee('SHS-HUMSS-G11 Amiable')
            ->assertSet('enrollmentStats.total', 4)
            ->assertSet('enrollmentStats.college_total', 3)
            ->assertSet('enrollmentStats.shs_total', 1);
    }

    public function test_admins_can_create_a_student_account_and_profile(): void
    {
        $admin = User::factory()->admin()->create();
        $department = Department::factory()->create();

        $this->actingAs($admin);

        Livewire::test('pages::admin.students')
            ->call('create')
            ->set('name', 'Juan Dela Cruz')
            ->set('email', 'juan@example.com')
            ->set('password', 'password123')
            ->set('student_no', '2026-00001')
            ->set('department_id', $department->id)
            ->set('program', 'BSIT')
            ->set('year_level', 2)
            ->call('save')
            ->assertHasNoErrors();

        $user = User::query()->where('email', 'juan@example.com')->firstOrFail();

        $this->assertSame(UserRole::Student, $user->role);
        $this->assertTrue($user->is_active);

        $this            ->assertDatabaseHas('students', [
            'user_id' => $user->id,
            'student_no' => '2026-00001',
            'department_id' => $department->id,
            'program' => 'BSIT',
            'year_level' => 2,
            'section' => null,
        ]);

        $this->assertDatabaseHas('audit_logs', ['action' => 'student.created']);
    }

    public function test_student_numbers_must_be_unique(): void
    {
        $admin = User::factory()->admin()->create();

        Student::factory()->create(['student_no' => '2026-00001']);

        $this->actingAs($admin);

        Livewire::test('pages::admin.students')
            ->call('create')
            ->set('name', 'Duplicate Student')
            ->set('email', 'duplicate@example.com')
            ->set('password', 'password123')
            ->set('student_no', '2026-00001')
            ->call('save')
            ->assertHasErrors(['student_no' => 'unique']);
    }

    public function test_admins_can_deactivate_a_student_account(): void
    {
        $admin = User::factory()->admin()->create();
        $student = Student::factory()->create();

        $this->actingAs($admin);

        Livewire::test('pages::admin.students')
            ->call('toggleActive', $student->id);

        $this->assertFalse($student->user->fresh()->is_active);
    }

    public function test_admins_can_import_students_from_csv(): void
    {
        $admin = User::factory()->admin()->create();
        $department = Department::factory()->create(['name' => 'Computer Science', 'code' => 'CS']);

        $this->actingAs($admin);

        $csv = "student_no,name,email,department,program,year_level\n2026-00010,Import Student One,import1@example.com,Computer Science,BSCS,3\n2026-00011,Import Student Two,import2@example.com,CS,BSIT,2";

        $importTest = Livewire::test('pages::admin.students')
            ->set('defaultImportPassword', 'password123')
            ->set('defaultImportPasswordConfirmation', 'password123')
            ->set('file', UploadedFile::fake()->createWithContent('students.csv', $csv))
            ->call('import')
            ->assertHasNoErrors()
            ->assertSee('2026-00010')
            ->assertSee('2026-00011');

        // Preview only: nothing persisted until the import is confirmed.
        $this->assertDatabaseMissing('students', ['student_no' => '2026-00010']);
        $this->assertDatabaseMissing('students', ['student_no' => '2026-00011']);

        $importTest->call('confirmImport')->assertHasNoErrors();

        $this->assertDatabaseHas('students', ['student_no' => '2026-00010', 'department_id' => $department->id, 'program' => 'BSCS', 'year_level' => 3, 'section' => null]);
        $this->assertDatabaseHas('students', ['student_no' => '2026-00011', 'department_id' => $department->id, 'program' => 'BSIT', 'year_level' => 2, 'section' => null]);
        $this->assertDatabaseHas('users', ['name' => 'Import Student One', 'role' => UserRole::Student]);
        $this->assertDatabaseHas('users', ['name' => 'Import Student Two', 'role' => UserRole::Student]);
    }

    public function test_import_reads_an_xlsx_that_is_named_csv(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin);

        // Real .xlsx bytes under a "*.csv" name, as some school exports ship.
        // Laravel Excel used to pick its CSV reader from the name and throw.
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray([
            ['student_no', 'name', 'email'],
            ['2026-00060', 'Misnamed File Student', 'misnamed@example.com'],
        ]);

        $path = sys_get_temp_dir().'/misnamed-student-import.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        $component = Livewire::test('pages::admin.students')
            ->set('defaultImportPassword', 'password123')
            ->set('defaultImportPasswordConfirmation', 'password123')
            ->set('file', UploadedFile::fake()->createWithContent('Masterlist.csv', (string) file_get_contents($path)))
            ->call('import');

        $component->assertHasNoErrors()->assertSee('2026-00060');

        $component->call('confirmImport');

        $this->assertDatabaseHas('students', ['student_no' => '2026-00060']);
    }

    public function test_import_hashes_the_default_password_once_for_all_students(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin);

        // bcrypt cost 12 x hundreds of rows exceeded the 120s request timeout.
        // Everyone imported with the same password shares one hash, and that
        // hash must still verify as the password they were given.
        $csv = "student_no,name,email\n2026-00080,Import Hash One,hash1@example.com\n2026-00081,Import Hash Two,hash2@example.com\n2026-00082,Import Hash Three,hash3@example.com";

        Livewire::test('pages::admin.students')
            ->set('defaultImportPassword', 'password123')
            ->set('defaultImportPasswordConfirmation', 'password123')
            ->set('file', UploadedFile::fake()->createWithContent('students.csv', $csv))
            ->call('import')
            ->assertHasNoErrors()
            ->call('confirmImport')
            ->assertHasNoErrors();

        $hashes = User::query()
            ->whereIn('id', Student::query()->whereIn('student_no', ['2026-00080', '2026-00081', '2026-00082'])->select('user_id'))
            ->pluck('password')
            ->unique();

        $this->assertCount(1, $hashes);
        $this->assertTrue(Hash::check('password123', (string) $hashes->first()));
    }

    public function test_import_builds_the_email_from_the_student_name(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin);

        // The address is built from the name and the file's Email column is
        // ignored. Two students with the same name share a local part, so the
        // second one gets a numeric suffix.
        $csv = "ID,\"Last Name\",\"First Name\",Email,Program,Section,Semester\n"
            ."4,PIANO,MIGUEL,miguel@example.com,BSIS,4,1st\n"
            .'5,PIANO,MIGUEL,miguel.piano@work.com,BSIS,4,1st';

        Livewire::test('pages::admin.students')
            ->set('defaultImportPassword', 'password123')
            ->set('defaultImportPasswordConfirmation', 'password123')
            ->set('file', UploadedFile::fake()->createWithContent('students_list.csv', $csv))
            ->call('import')
            ->assertHasNoErrors()
            ->assertSee('miguelpiano@example.com')
            ->assertSee('miguelpiano2@example.com')
            ->call('confirmImport')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('users', ['email' => 'miguelpiano@example.com', 'name' => 'MIGUEL PIANO']);
        $this->assertDatabaseHas('users', ['email' => 'miguelpiano2@example.com', 'name' => 'MIGUEL PIANO']);
        $this->assertDatabaseMissing('users', ['email' => 'miguel@example.com']);
        $this->assertDatabaseMissing('users', ['email' => 'miguel.piano@work.com']);
    }

    public function test_import_pads_student_numbers_and_sets_the_department_from_the_program(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin);

        $csv = "ID,\"Last Name\",\"First Name\",Email,Program,Section,Semester\n"
            ."4,GONZALES,BLESSIE,blessie@example.com,BSIS,4,1st\n"
            ."12,ABEJUELA,SHAMELLA,,SHS-HUMSS,G11 Amiable,2nd Semester\n"
            .'1543,MONFORTE,ANNE,anne@example.com,ACT-MM,1,1st';

        $component = Livewire::test('pages::admin.students')
            ->set('defaultImportPassword', 'password123')
            ->set('defaultImportPasswordConfirmation', 'password123')
            ->set('file', UploadedFile::fake()->createWithContent('students_list.csv', $csv))
            ->call('import');

        $component->assertHasNoErrors()
            ->assertSee('004')
            ->assertSee('012')
            ->assertSee('COLLEGE');

        $component->call('confirmImport')->assertHasNoErrors();

        $college = Department::query()->where('code', 'COLLEGE')->firstOrFail();
        $seniorHigh = Department::query()->where('code', 'SHS')->firstOrFail();

        $this->assertDatabaseHas('students', ['student_no' => '004', 'program' => 'BSIS', 'department_id' => $college->id, 'section' => '4']);
        $this->assertDatabaseHas('students', ['student_no' => '012', 'program' => 'SHS-HUMSS', 'department_id' => $seniorHigh->id, 'section' => 'G11 Amiable']);
        $this->assertDatabaseHas('students', ['student_no' => '1543', 'program' => 'ACT-MM', 'department_id' => $college->id, 'section' => '1']);
    }

    public function test_reimporting_adopts_a_previously_unpadded_student_number_instead_of_duplicating(): void
    {
        $admin = User::factory()->admin()->create();

        // Students imported before the padding rule were stored as "4".
        Student::factory()->create(['student_no' => '4', 'program' => 'BSIS']);

        $this->actingAs($admin);

        $csv = "ID,\"Last Name\",\"First Name\",Email,Program\n4,GONZALES,BLESSIE,blessie@example.com,BSIS";

        Livewire::test('pages::admin.students')
            ->set('defaultImportPassword', 'password123')
            ->set('defaultImportPasswordConfirmation', 'password123')
            ->set('file', UploadedFile::fake()->createWithContent('students_list.csv', $csv))
            ->call('import')
            ->assertHasNoErrors()
            ->call('confirmImport')
            ->assertHasNoErrors();

        $this->assertSame(1, Student::query()->count());
        $this->assertDatabaseHas('students', ['student_no' => '004', 'program' => 'BSIS']);
        $this->assertSame('BLESSIE GONZALES', Student::query()->firstOrFail()->user->name);
    }

    public function test_import_keeps_the_sheet_with_student_rows_when_the_workbook_has_helper_sheets(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin);

        // A Masterlist with helper sheets after the student sheet: the last
        // sheet used to overwrite the parsed rows and the preview came out empty.
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->setTitle('college')->fromArray([
            ['ID Number', 'Last Name', 'First Name', 'Middle Name'],
            ['2026-00070', 'REYES', 'ANA', 'Cruz'],
        ]);
        $spreadsheet->createSheet()->setTitle('SUMMARY')->fromArray([
            ['Grade', 'Section', 'Adviser'],
            ['G11', 'Amiable', 'S. Ramirez'],
        ]);

        $path = sys_get_temp_dir().'/multisheet-student-import.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        $component = Livewire::test('pages::admin.students')
            ->set('defaultImportPassword', 'password123')
            ->set('defaultImportPasswordConfirmation', 'password123')
            ->set('file', UploadedFile::fake()->createWithContent('Masterlist.xlsx', (string) file_get_contents($path)))
            ->call('import');

        $component->assertHasNoErrors()->assertSee('ANA C. REYES');

        $component->call('confirmImport');

        $this->assertDatabaseHas('students', ['student_no' => '2026-00070']);
    }

    public function test_import_rejects_invalid_file(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin);

        Livewire::test('pages::admin.students')
            ->set('defaultImportPassword', 'password123')
            ->set('defaultImportPasswordConfirmation', 'password123')
            ->set('file', UploadedFile::fake()->create('students.pdf', 1, 'application/pdf'))
            ->call('import')
            ->assertHasErrors(['file' => 'mimes']);
    }

    public function test_admins_can_import_masterlist_layout_with_repeated_headers(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin);

        $header = 'Section,Date,ID Number,Last Name,First Name,Middle Name,Contact Number,Sex,BirthDate,,Course';
        $csv = implode("\n", [
            $header,
            ',,20260001,CRUZ,JUAN,Santos,,,,,BSIT - 2',
            ',,,NOIDLAST,ANA,,,,,,BSIS - 1',
            $header,
            ',,20260003,DELAROSA,MARIA,Clara,,,,,BSIS-3',
        ]);

        Livewire::test('pages::admin.students')
            ->set('defaultImportPassword', 'password123')
            ->set('defaultImportPasswordConfirmation', 'password123')
            ->set('file', UploadedFile::fake()->createWithContent('Masterlist.csv', $csv))
            ->call('import')
            ->assertHasNoErrors()
            ->assertSee('JUAN S. CRUZ')
            ->assertSee('IMPORTED-0001')
            ->assertSee('MARIA C. DELAROSA')
            ->call('confirmImport')
            ->assertHasNoErrors();

        $this->assertCount(3, Student::query()->get());

        $first = Student::query()->where('student_no', '20260001')->firstOrFail();
        $this->assertSame('JUAN S. CRUZ', $first->user->name);
        $this->assertSame('BSIT', $first->program);
        $this->assertSame(2, $first->year_level);

        $generated = Student::query()->where('student_no', 'IMPORTED-0001')->firstOrFail();
        $this->assertSame('BSIS', $generated->program);
        $this->assertSame(1, $generated->year_level);
        $this->assertStringEndsWith('@example.com', $generated->user->email);

        $third = Student::query()->where('student_no', '20260003')->firstOrFail();
        $this->assertSame('MARIA C. DELAROSA', $third->user->name);
        $this->assertSame('BSIS', $third->program);
        $this->assertSame(3, $third->year_level);
    }

    public function test_import_rejects_file_over_10mb(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin);

        // The 10,241 KB fake exceeds Livewire's temp-upload max:10240 rule,
        // so it is rejected during set('file') before import() runs. The
        // component error bag then reports the file as required/missing.
        // Assert the user-facing rejection: an error on 'file' whose
        // message names the 10240 KB cap (not the component's own message).
        $component = Livewire::test('pages::admin.students')
            ->set('defaultImportPassword', 'password123')
            ->set('defaultImportPasswordConfirmation', 'password123')
            ->set('file', UploadedFile::fake()->create('students.csv', 10241, 'text/csv'));

        $component->assertHasErrors('file');

        $this->assertStringContainsString(
            '10240',
            $component->errors()->first('file')
        );
    }

    public function test_import_passwords_must_match(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin);

        $csv = "student_no,name,email,department,program,year_level\n2026-00099,Dummy Name,dummy@example.com,CS,BSIT,1";

        Livewire::test('pages::admin.students')
            ->set('defaultImportPassword', 'password123')
            ->set('defaultImportPasswordConfirmation', 'wrongpassword')
            ->set('file', UploadedFile::fake()->createWithContent('students.csv', $csv))
            ->call('import')
            ->assertHasErrors(['defaultImportPasswordConfirmation' => __('The passwords must match.')]);

        $this->assertDatabaseMissing('students', ['student_no' => '2026-00099']);
    }

    public function test_admins_can_edit_imported_student_before_finalizing(): void
    {
        $admin = User::factory()->admin()->create();
        Department::factory()->create(['name' => 'Computer Science', 'code' => 'CS']);

        $this->actingAs($admin);

        $csv = "student_no,name,email,department,program,year_level\n2026-00020,Edit Me Student,editme@example.com,Computer Science,BSCS,3";

        $importTest = Livewire::test('pages::admin.students')
            ->set('defaultImportPassword', 'password123')
            ->set('defaultImportPasswordConfirmation', 'password123')
            ->set('file', UploadedFile::fake()->createWithContent('students.csv', $csv))
            ->call('import');

        $importTest->assertHasNoErrors();

        $importTest->call('editImportedStudent', 0)
            ->set('importedName', 'Edit Me Student Updated')
            ->set('importedEmail', 'editmeupdated@example.com')
            ->set('importedProgram', 'BSIT')
            ->call('saveImportedStudent')
            ->assertHasNoErrors()
            ->assertSee('Edit Me Student Updated');

        // Edits live only in the preview until the import is confirmed.
        $this->assertDatabaseMissing('students', ['student_no' => '2026-00020']);

        $importTest->call('confirmImport')->assertHasNoErrors();

        $student = Student::query()->where('student_no', '2026-00020')->firstOrFail();
        $this->assertSame('Edit Me Student Updated', $student->user->name);
        $this->assertSame('editmeupdated@example.com', $student->user->email);
        $this->assertSame('BSIT', $student->program);
    }

    public function test_admins_can_deactivate_imported_student_before_finalizing(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin);

        $csv = "student_no,name,email,department,program,year_level\n2026-00030,Deactivate Me Student,deactivateme@example.com,Computer Science,BSIT,1";

        $importTest = Livewire::test('pages::admin.students')
            ->set('defaultImportPassword', 'password123')
            ->set('defaultImportPasswordConfirmation', 'password123')
            ->set('file', UploadedFile::fake()->createWithContent('students.csv', $csv))
            ->call('import');

        $importTest->assertHasNoErrors();

        $importTest->call('deactivateImportedStudent', 0);

        // Deactivated in the preview => skipped on confirm.
        $importTest->call('confirmImport')->assertHasNoErrors();

        $this->assertDatabaseMissing('students', ['student_no' => '2026-00030']);
    }

    public function test_confirming_import_clears_preview_list(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin);

        $csv = "student_no,name,email,department,program,year_level\n2026-00040,Confirm Me,confirmme@example.com,Computer Science,BSIT,1";

        $importTest = Livewire::test('pages::admin.students')
            ->set('defaultImportPassword', 'password123')
            ->set('defaultImportPasswordConfirmation', 'password123')
            ->set('file', UploadedFile::fake()->createWithContent('students.csv', $csv))
            ->call('import');

        $importTest->assertHasNoErrors();

        $importTest->call('confirmImport');

        $this->assertDatabaseHas('students', ['student_no' => '2026-00040']);
        $importTest->assertSet('importedStudents', null);
    }

    public function test_cancelling_import_clears_preview_list(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin);

        $csv = "student_no,name,email,department,program,year_level\n2026-00050,Cancel Me,cancelme@example.com,Computer Science,BSIT,1";

        $importTest = Livewire::test('pages::admin.students')
            ->set('defaultImportPassword', 'password123')
            ->set('defaultImportPasswordConfirmation', 'password123')
            ->set('file', UploadedFile::fake()->createWithContent('students.csv', $csv))
            ->call('import');

        $importTest->assertHasNoErrors();

        $importTest->call('cancelImport');

        $this->assertDatabaseMissing('students', ['student_no' => '2026-00050']);
        $importTest->assertSet('importedStudents', null);
    }
}
