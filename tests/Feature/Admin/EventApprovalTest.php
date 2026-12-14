<?php

namespace Tests\Feature\Admin;

use App\Enums\EventStatus;
use App\Models\Event;
use App\Models\User;
use App\Notifications\EventApproved;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class EventApprovalTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_admins_cannot_view_the_approval_page(): void
    {
        $organizer = User::factory()->organizer()->create();

        $this->actingAs($organizer)
            ->get(route('admin.events.index'))
            ->assertForbidden();
    }

    public function test_admins_can_approve_a_pending_event(): void
    {
        $admin = User::factory()->admin()->create();
        $event = Event::factory()->pending()->create();

        $this->actingAs($admin);

        Livewire::test('pages::admin.events')
            ->call('approve', $event->id)
            ->assertHasNoErrors();

        $event->refresh();

        $this->assertSame(EventStatus::Published, $event->status);
        $this->assertSame($admin->id, $event->approved_by);
        $this->assertNotNull($event->approved_at);
        $this->assertNull($event->rejection_reason);

        $this->assertDatabaseHas('audit_logs', ['action' => 'event.approved']);
    }

    public function test_approving_event_notifies_all_students(): void
    {
        Notification::fake();

        $admin = User::factory()->admin()->create();
        $event = Event::factory()->pending()->create();

        // Create multiple students
        $student1 = User::factory()->student()->create();
        $student2 = User::factory()->student()->create();
        User::factory()->organizer()->create(); // Should not be notified
        User::factory()->inactive()->student()->create(); // Should not be notified (inactive)

        $this->actingAs($admin);

        Livewire::test('pages::admin.events')
            ->call('approve', $event->id)
            ->assertHasNoErrors();

        // Assert notifications were sent to active students only
        Notification::assertSentTo($student1, EventApproved::class, function ($notification) use ($event, $student1) {
            $data = $notification->toArray($student1);

            return $notification->event->id === $event->id
                && data_get($data, 'icon') === 'check-circle'
                && data_get($data, 'color') === 'green'
                && str_contains(data_get($data, 'url'), route('events.show', ['event' => $event]));
        });

        Notification::assertSentTo($student2, EventApproved::class, function ($notification) use ($event) {
            return $notification->event->id === $event->id;
        });
    }

    public function test_approval_stores_in_app_notifications_without_a_queue_worker(): void
    {
        config(['queue.default' => 'database']);

        $admin = User::factory()->admin()->create();
        $student = User::factory()->student()->create();
        $event = Event::factory()->pending()->create();

        $this->actingAs($admin);

        Livewire::test('pages::admin.events')
            ->call('approve', $event->id)
            ->assertHasNoErrors();

        $this->assertSame(1, $student->notifications()->count());
        $this->assertStringContainsString(
            $event->title,
            (string) $student->notifications()->firstOrFail()->data['title']
        );
    }

    public function test_admins_can_reject_a_pending_event_with_a_reason(): void
    {
        $admin = User::factory()->admin()->create();
        $event = Event::factory()->pending()->create();

        $this->actingAs($admin);

        Livewire::test('pages::admin.events')
            ->call('openReject', $event->id)
            ->set('rejectionReason', 'The venue is double booked.')
            ->call('reject')
            ->assertHasNoErrors();

        $event->refresh();

        $this->assertSame(EventStatus::Rejected, $event->status);
        $this->assertSame('The venue is double booked.', $event->rejection_reason);
        $this->assertNull($event->approved_by);

        $this->assertDatabaseHas('audit_logs', ['action' => 'event.rejected']);
    }

    public function test_rejecting_requires_a_reason(): void
    {
        $admin = User::factory()->admin()->create();
        $event = Event::factory()->pending()->create();

        $this->actingAs($admin);

        Livewire::test('pages::admin.events')
            ->call('openReject', $event->id)
            ->set('rejectionReason', '')
            ->call('reject')
            ->assertHasErrors(['rejectionReason' => 'required']);

        $this->assertSame(EventStatus::Pending, $event->fresh()->status);
    }

    public function test_all_events_are_paginated_ten_per_page(): void
    {
        $admin = User::factory()->admin()->create();

        foreach (range(1, 11) as $number) {
            $title = match ($number) {
                1 => 'First Approval Event',
                11 => 'Last Approval Event',
                default => "Filler Approval Event {$number}",
            };

            Event::factory()->published()->create([
                'title' => $title,
                'starts_at' => now()->addDays($number),
                'ends_at' => now()->addDays($number)->addHours(2),
            ]);
        }

        $this->actingAs($admin);

        Livewire::test('pages::admin.events')
            ->assertSee('Last Approval Event')
            ->assertDontSee('First Approval Event')
            ->call('gotoPage', 2)
            ->assertSee('First Approval Event')
            ->assertDontSee('Last Approval Event');
    }

    public function test_published_events_cannot_be_approved_again(): void
    {
        $admin = User::factory()->admin()->create();
        $event = Event::factory()->published()->create();

        $this->actingAs($admin);

        Livewire::test('pages::admin.events')
            ->call('approve', $event->id);

        $this->assertSame(EventStatus::Published, $event->fresh()->status);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'event.approved', 'auditable_id' => $event->id]);
    }
}
