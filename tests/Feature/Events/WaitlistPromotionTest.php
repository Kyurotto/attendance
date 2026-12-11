<?php

namespace Tests\Feature\Events;

use App\Enums\RegistrationStatus;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use App\Notifications\WaitlistPromoted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class WaitlistPromotionTest extends TestCase
{
    use RefreshDatabase;

    public function test_cancelling_a_registration_promotes_the_longest_waiting_attendee(): void
    {
        $event = $this->openEvent(maxParticipants: 2);
        $attendee = User::factory()->student()->create();
        $first = Registration::factory()->create(['event_id' => $event->id, 'user_id' => $attendee->id]);
        $oldest = Registration::factory()->waitlisted()->create(['event_id' => $event->id]);
        $newest = Registration::factory()->waitlisted()->create(['event_id' => $event->id]);

        $this->actingAs($attendee);

        Livewire::test('pages::events.show', ['event' => $event])
            ->call('cancel')
            ->assertHasNoErrors();

        $this->assertSame(RegistrationStatus::Cancelled, $first->refresh()->status);
        $this->assertSame(RegistrationStatus::Registered, $oldest->refresh()->status);
        $this->assertSame(RegistrationStatus::Waitlisted, $newest->refresh()->status);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'registration.promoted',
            'auditable_id' => $oldest->id,
        ]);
    }

    public function test_the_promoted_attendee_is_notified_by_email(): void
    {
        Notification::fake();

        $event = $this->openEvent(maxParticipants: 1);
        $attendee = User::factory()->student()->create();
        Registration::factory()->create(['event_id' => $event->id, 'user_id' => $attendee->id]);
        $waitlisted = Registration::factory()->waitlisted()->create(['event_id' => $event->id]);

        $this->actingAs($attendee);

        Livewire::test('pages::events.show', ['event' => $event])->call('cancel');

        Notification::assertSentTo($waitlisted->user, WaitlistPromoted::class);
        Notification::assertNotSentTo($attendee, WaitlistPromoted::class);
    }

    public function test_promotion_records_the_automatic_source(): void
    {
        $event = $this->openEvent(maxParticipants: 1);
        $attendee = User::factory()->student()->create();
        Registration::factory()->create(['event_id' => $event->id, 'user_id' => $attendee->id]);
        $waitlisted = Registration::factory()->waitlisted()->create(['event_id' => $event->id]);

        $this->actingAs($attendee);

        Livewire::test('pages::events.show', ['event' => $event])->call('cancel');

        $log = AuditLog::query()
            ->where('action', 'registration.promoted')
            ->where('auditable_id', $waitlisted->id)
            ->firstOrFail();

        $this->assertSame('automatic', $log->meta['source'] ?? null);
    }

    public function test_leaving_the_waitlist_does_not_promote_anyone(): void
    {
        $event = $this->openEvent(maxParticipants: 1);
        Registration::factory()->create(['event_id' => $event->id]);

        $leaving = User::factory()->student()->create();
        $leavingRegistration = Registration::factory()->waitlisted()->create([
            'event_id' => $event->id,
            'user_id' => $leaving->id,
        ]);

        $remaining = Registration::factory()->waitlisted()->create(['event_id' => $event->id]);

        $this->actingAs($leaving);

        Livewire::test('pages::events.show', ['event' => $event])->call('cancel');

        $this->assertSame(RegistrationStatus::Cancelled, $leavingRegistration->refresh()->status);
        $this->assertSame(RegistrationStatus::Waitlisted, $remaining->refresh()->status);
    }

    public function test_promotion_refreshes_the_registration_timestamp(): void
    {
        $event = $this->openEvent(maxParticipants: 1);
        $attendee = User::factory()->student()->create();
        Registration::factory()->create(['event_id' => $event->id, 'user_id' => $attendee->id]);

        $waitlisted = Registration::factory()->waitlisted()->create([
            'event_id' => $event->id,
            'registered_at' => now()->subDays(3),
        ]);

        $this->actingAs($attendee);

        Livewire::test('pages::events.show', ['event' => $event])->call('cancel');

        $this->assertTrue($waitlisted->refresh()->registered_at->greaterThan(now()->subHour()));
    }

    public function test_an_officer_can_promote_a_specific_attendee_and_the_attendee_is_notified(): void
    {
        Notification::fake();

        $event = $this->openEvent(maxParticipants: 2);
        $officer = $this->assignOfficer($event);

        Registration::factory()->create(['event_id' => $event->id]);
        $first = Registration::factory()->waitlisted()->create(['event_id' => $event->id]);
        $second = Registration::factory()->waitlisted()->create(['event_id' => $event->id]);

        $this->actingAs($officer);

        Livewire::test('pages::events.attendees', ['event' => $event])
            ->call('promote', $second->id)
            ->assertHasNoErrors();

        $this->assertSame(RegistrationStatus::Waitlisted, $first->refresh()->status);
        $this->assertSame(RegistrationStatus::Registered, $second->refresh()->status);
        Notification::assertSentTo($second->user, WaitlistPromoted::class);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'registration.promoted',
            'auditable_id' => $second->id,
        ]);
    }

    public function test_a_promoted_attendee_receives_a_working_ticket(): void
    {
        $event = $this->openEvent(maxParticipants: 1);
        $attendee = User::factory()->student()->create();
        Registration::factory()->create(['event_id' => $event->id, 'user_id' => $attendee->id]);
        $waitlisted = Registration::factory()->waitlisted()->create(['event_id' => $event->id]);

        $this->actingAs($attendee);

        Livewire::test('pages::events.show', ['event' => $event])->call('cancel');

        $waitlisted->refresh();

        $this->assertTrue($waitlisted->isActive());
        $this->assertNotEmpty($waitlisted->qr_token);
        $this->assertStringContainsString($waitlisted->qr_token, $waitlisted->qrUrl());
    }

    private function openEvent(int $maxParticipants = 100): Event
    {
        return Event::factory()->published()->create([
            'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(2)->addHours(3),
            'registration_deadline' => now()->addDay(),
            'max_participants' => $maxParticipants,
        ]);
    }

    private function assignOfficer(Event $event): User
    {
        $officer = User::factory()->officer()->create();

        $event->officers()->attach($officer);

        return $officer;
    }
}
