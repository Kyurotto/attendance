<?php

namespace Tests\Feature\Admin;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_audit_logs_are_paginated_ten_per_page(): void
    {
        $admin = User::factory()->admin()->create();

        foreach (range(1, 11) as $number) {
            $description = match ($number) {
                1 => 'First Audit Entry',
                11 => 'Last Audit Entry',
                default => "Filler Audit Entry {$number}",
            };

            AuditLog::create([
                'user_id' => $admin->id,
                'action' => 'test.action',
                'description' => $description,
                'ip_address' => '127.0.0.1',
            ]);
        }

        $this->actingAs($admin);

        Livewire::test('pages::admin.audit-log')
            ->assertSee('Last Audit Entry')
            ->assertDontSee('First Audit Entry')
            ->call('gotoPage', 2)
            ->assertSee('First Audit Entry')
            ->assertDontSee('Last Audit Entry');
    }
}
