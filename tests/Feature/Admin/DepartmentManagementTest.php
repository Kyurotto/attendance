<?php

namespace Tests\Feature\Admin;

use App\Models\Department;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DepartmentManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_admins_can_view_the_department_page(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('admin.departments.index'))
            ->assertOk();
    }

    public function test_non_admins_cannot_view_the_department_page(): void
    {
        $organizer = User::factory()->organizer()->create();
        $student = User::factory()->student()->create();

        $this->actingAs($organizer)
            ->get(route('admin.departments.index'))
            ->assertForbidden();

        $this->actingAs($student)
            ->get(route('admin.departments.index'))
            ->assertForbidden();
    }

    public function test_departments_are_paginated_ten_per_page(): void
    {
        $admin = User::factory()->admin()->create();

        foreach (range(1, 10) as $number) {
            Department::factory()->create([
                'code' => 'FILLER'.$number,
                'name' => 'Filler Department '.$number,
            ]);
        }

        Department::factory()->create([
            'code' => 'ZZLAST',
            'name' => 'ZLast Department',
        ]);

        $this->actingAs($admin);

        Livewire::test('pages::admin.departments')
            ->assertSee('Filler Department 1')
            ->assertDontSee('ZLast Department')
            ->call('gotoPage', 2)
            ->assertSee('ZLast Department')
            ->assertDontSee('Filler Department 1');
    }

    public function test_admins_can_create_a_department(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin);

        Livewire::test('pages::admin.departments')
            ->call('create')
            ->set('code', 'cte')
            ->set('name', 'College of Teacher Education')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('departments', [
            'code' => 'CTE',
            'name' => 'College of Teacher Education',
        ]);

        $this->assertDatabaseHas('audit_logs', ['action' => 'department.created']);
    }

    public function test_department_codes_must_be_unique(): void
    {
        $admin = User::factory()->admin()->create();

        Department::factory()->create(['code' => 'CCS']);

        $this->actingAs($admin);

        Livewire::test('pages::admin.departments')
            ->call('create')
            ->set('code', 'CCS')
            ->set('name', 'Another College')
            ->call('save')
            ->assertHasErrors(['code' => 'unique']);
    }

    public function test_departments_with_students_cannot_be_deleted(): void
    {
        $admin = User::factory()->admin()->create();
        $department = Department::factory()->create();

        Student::factory()->create(['department_id' => $department->id]);

        $this->actingAs($admin);

        Livewire::test('pages::admin.departments')
            ->call('delete', $department->id);

        $this->assertDatabaseHas('departments', ['id' => $department->id]);
    }
}
