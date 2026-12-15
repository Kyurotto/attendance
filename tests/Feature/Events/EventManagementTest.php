<?php

namespace Tests\Feature\Events;

use App\Enums\EventStatus;
use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class EventManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_students_cannot_access_event_management(): void
    {
        $student = User::factory()->student()->create();

        $this->actingAs($student)
            ->get(route('events.index'))
            ->assertForbidden();

        $this->actingAs($student)
            ->get(route('events.create'))
            ->assertForbidden();
    }

    public function test_organizers_can_view_the_event_page(): void
    {
        $organizer = User::factory()->organizer()->create();

        $this->actingAs($organizer)
            ->get(route('events.index'))
            ->assertOk();
    }

    public function test_organizers_can_save_a_draft_event(): void
    {
        $organizer = User::factory()->organizer()->create();
        $officer = User::factory()->officer()->create();

        $this->actingAs($organizer);

        Livewire::test('pages::events.form')
            ->set('title', 'Campus Clean-Up Drive')
            ->set('description', 'A morning clean-up around the campus grounds.')
            ->set('venue', 'Main Gate')
            ->set('starts_at', '2026-12-20T08:00')
            ->set('ends_at', '2026-12-20T11:00')
            ->set('max_participants', 80)
            ->set('officer_ids', [$officer->id])
            ->call('save', false)
            ->assertHasNoErrors();

        $event = Event::query()->where('title', 'Campus Clean-Up Drive')->firstOrFail();

        $this->assertSame(EventStatus::Draft, $event->status);
        $this->assertSame('campus-clean-up-drive', $event->slug);
        $this->assertSame($organizer->id, $event->organizer_id);
        $this->assertNull($event->submitted_at);
        $this->assertTrue($event->officers->contains($officer));
    }

    public function test_organizers_can_submit_an_event_for_approval(): void
    {
        $organizer = User::factory()->organizer()->create();

        $this->actingAs($organizer);

        Livewire::test('pages::events.form')
            ->set('title', 'Science Fair')
            ->set('venue', 'Gymnasium')
            ->set('starts_at', '2027-01-15T09:00')
            ->call('save', true)
            ->assertHasNoErrors();

        $event = Event::query()->where('title', 'Science Fair')->firstOrFail();

        $this->assertSame(EventStatus::Pending, $event->status);
        $this->assertNotNull($event->submitted_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'event.submitted']);
    }

    public function test_event_titles_and_venues_are_required(): void
    {
        $organizer = User::factory()->organizer()->create();

        $this->actingAs($organizer);

        Livewire::test('pages::events.form')
            ->set('title', '')
            ->set('venue', '')
            ->set('starts_at', '')
            ->call('save', false)
            ->assertHasErrors(['title' => 'required', 'venue' => 'required', 'starts_at' => 'required']);
    }

    public function test_organizers_cannot_edit_another_organizers_event(): void
    {
        $organizer = User::factory()->organizer()->create();
        $otherEvent = Event::factory()->create();

        $this->actingAs($organizer)
            ->get(route('events.edit', $otherEvent))
            ->assertForbidden();
    }

    public function test_published_events_can_be_edited_by_organizer(): void
    {
        $organizer = User::factory()->organizer()->create();
        $event = Event::factory()->published()->create(['organizer_id' => $organizer->id]);

        $this->actingAs($organizer)
            ->get(route('events.edit', $event))
            ->assertOk();
    }

    public function test_organizers_can_update_their_own_draft(): void
    {
        $organizer = User::factory()->organizer()->create();
        $event = Event::factory()->create([
            'organizer_id' => $organizer->id,
            'title' => 'Old Title',
        ]);

        $this->actingAs($organizer);

        Livewire::test('pages::events.form', ['event' => $event])
            ->set('title', 'New Title')
            ->call('save', false)
            ->assertHasNoErrors();

        $event->refresh();

        $this->assertSame('New Title', $event->title);
        $this->assertSame('new-title', $event->slug);
        $this->assertSame(EventStatus::Draft, $event->status);
    }

    public function test_organizers_can_delete_their_own_draft(): void
    {
        $organizer = User::factory()->organizer()->create();
        $event = Event::factory()->create(['organizer_id' => $organizer->id]);

        $this->actingAs($organizer);

        Livewire::test('pages::events.index')
            ->call('delete', $event->id);

        $this->assertSoftDeleted('events', ['id' => $event->id]);
    }

    public function test_organizer_updating_published_event_does_not_notify_students(): void
    {
        Notification::fake();

        $organizer = User::factory()->organizer()->create();
        $event = Event::factory()->published()->create(['organizer_id' => $organizer->id]);

        User::factory()->student()->create();

        $this->actingAs($organizer);

        Livewire::test('pages::events.form', ['event' => $event])
            ->set('title', 'Updated Title')
            ->set('venue', 'Updated Venue')
            ->set('starts_at', $event->starts_at->format('Y-m-d\TH:i'))
            ->call('save', false)
            ->assertHasNoErrors();

        Notification::assertNothingSent();
    }

    public function test_admin_updating_published_event_does_not_notify_students(): void
    {
        Notification::fake();

        $admin = User::factory()->admin()->create();
        $event = Event::factory()->published()->create();

        User::factory()->student()->create();

        $this->actingAs($admin);

        Livewire::test('pages::events.form', ['event' => $event])
            ->set('title', 'Admin Updated Title')
            ->set('venue', 'Admin Updated Venue')
            ->set('starts_at', $event->starts_at->format('Y-m-d\TH:i'))
            ->call('save', false)
            ->assertHasNoErrors();

        Notification::assertNothingSent();
    }

    public function test_draft_event_update_does_not_notify_students(): void
    {
        Notification::fake();

        $organizer = User::factory()->organizer()->create();
        $event = Event::factory()->create(['organizer_id' => $organizer->id, 'status' => EventStatus::Draft]);

        $student = User::factory()->student()->create();

        $this->actingAs($organizer);

        Livewire::test('pages::events.form', ['event' => $event])
            ->set('title', 'Updated Draft Title')
            ->call('save', false)
            ->assertHasNoErrors();

        Notification::assertNothingSent();
    }

    public function test_editing_a_published_event_keeps_it_published_without_reapproval(): void
    {
        Notification::fake();

        $organizer = User::factory()->organizer()->create();
        $event = Event::factory()->published()->create(['organizer_id' => $organizer->id]);
        $approvedBy = $event->approved_by;

        $this->actingAs($organizer);

        Livewire::test('pages::events.form', ['event' => $event])
            ->set('title', 'Submitted for Re-approval')
            ->call('save', true)
            ->assertHasNoErrors()
            ->assertRedirect(route('events.index'));

        $event->refresh();
        $this->assertSame(EventStatus::Published, $event->status);
        $this->assertSame($approvedBy, $event->approved_by);
        $this->assertNotNull($event->approved_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'event.updated']);

        Notification::assertNothingSent();
    }

    public function test_editing_an_event_returns_to_a_fresh_events_list(): void
    {
        $organizer = User::factory()->organizer()->create();
        $event = Event::factory()->published()->create(['organizer_id' => $organizer->id, 'title' => 'Old Title']);

        $this->actingAs($organizer);

        Livewire::test('pages::events.form', ['event' => $event])
            ->set('title', 'New Title')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('events.index'));

        $this->get(route('events.index'))
            ->assertOk()
            ->assertSee('New Title')
            ->assertDontSee('Old Title')
            ->assertSee('toast-show', false);
    }
}
