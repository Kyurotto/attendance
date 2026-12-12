<?php

namespace Tests\Feature\Admin;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_admins_cannot_view_the_user_page(): void
    {
        $organizer = User::factory()->organizer()->create();

        $this->actingAs($organizer)
            ->get(route('admin.users.index'))
            ->assertForbidden();
    }

    public function test_users_are_paginated_ten_per_page(): void
    {
        $admin = User::factory()->admin()->create(['name' => 'ZAdmin Tester']);

        foreach (range(1, 10) as $number) {
            User::factory()->student()->create([
                'name' => 'Filler User '.$number,
            ]);
        }

        User::factory()->student()->create(['name' => 'AExcluded User']);

        $this->actingAs($admin);

        Livewire::test('pages::admin.users')
            ->assertSee('AExcluded User')
            ->assertDontSee('ZAdmin Tester')
            ->call('gotoPage', 2)
            ->assertSee('ZAdmin Tester')
            ->assertDontSee('AExcluded User');
    }

    public function test_admins_can_change_another_users_role(): void
    {
        $admin = User::factory()->admin()->create();
        $student = User::factory()->student()->create();

        $this->actingAs($admin);

        Livewire::test('pages::admin.users')
            ->call('updateRole', $student->id, UserRole::Officer->value)
            ->assertHasNoErrors();

        $this->assertSame(UserRole::Officer, $student->fresh()->role);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.role_changed']);
    }

    public function test_admins_cannot_change_their_own_role(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin);

        Livewire::test('pages::admin.users')
            ->call('updateRole', $admin->id, UserRole::Student->value);

        $this->assertSame(UserRole::Admin, $admin->fresh()->role);
    }

    public function test_admins_cannot_deactivate_their_own_account(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin);

        Livewire::test('pages::admin.users')
            ->call('toggleActive', $admin->id);

        $this->assertTrue($admin->fresh()->is_active);
    }

    public function test_admins_can_deactivate_another_account(): void
    {
        $admin = User::factory()->admin()->create();
        $officer = User::factory()->officer()->create();

        $this->actingAs($admin);

        Livewire::test('pages::admin.users')
            ->call('toggleActive', $officer->id);

        $this->assertFalse($officer->fresh()->is_active);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.deactivated']);
    }
}
