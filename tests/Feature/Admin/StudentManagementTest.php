<?php

namespace Tests\Feature\Admin;

use App\Enums\UserRole;
use App\Models\Department;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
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

        $this->assertDatabaseHas('students', [
            'user_id' => $user->id,
            'student_no' => '2026-00001',
            'department_id' => $department->id,
            'program' => 'BSIT',
            'year_level' => 2,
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
}
