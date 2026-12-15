<?php

namespace Tests\Feature\Events;

use App\Enums\RegistrationStatus;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_students_can_register_for_a_published_event(): void
    {
        $student = User::factory()->student()->create();
        $event = $this->openEvent();

        $this->actingAs($student);

        Livewire::test('pages::events.show', ['event' => $event])
            ->call('register')
            ->assertHasNoErrors();

        $registration = Registration::query()->where('event_id', $event->id)->firstOrFail();

        $this->assertSame($student->id, $registration->user_id);
        $this->assertSame(RegistrationStatus::Registered, $registration->status);
        $this->assertNotEmpty($registration->qr_token);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'registration.created',
            'auditable_id' => $registration->id,
        ]);
    }

    public function test_unpublished_events_are_not_visible_to_students(): void
    {
        $student = User::factory()->student()->create();
        $event = Event::factory()->create();

        $this->actingAs($student)
            ->get(route('events.show', $event))
            ->assertNotFound();
    }

    public function test_a_student_cannot_register_twice_for_the_same_event(): void
    {
        $student = User::factory()->student()->create();
        $event = $this->openEvent();

        $this->actingAs($student);

        Livewire::test('pages::events.show', ['event' => $event])->call('register');
        Livewire::test('pages::events.show', ['event' => $event])->call('register');

        $this->assertSame(1, Registration::query()->where('event_id', $event->id)->count());
    }

    public function test_registration_closes_at_the_deadline(): void
    {
        $student = User::factory()->student()->create();
        $event = Event::factory()->published()->create([
            'starts_at' => now()->addDays(3),
            'ends_at' => now()->addDays(3)->addHours(2),
            'registration_deadline' => now()->subMinute(),
        ]);

        $this->actingAs($student);

        Livewire::test('pages::events.show', ['event' => $event])->call('register');

        $this->assertDatabaseMissing('registrations', ['event_id' => $event->id]);
    }

    public function test_a_full_event_waitlists_new_registrations(): void
    {
        $event = $this->openEvent(maxParticipants: 1);
        Registration::factory()->create(['event_id' => $event->id]);
        $student = User::factory()->student()->create();

        $this->actingAs($student);

        Livewire::test('pages::events.show', ['event' => $event])->call('register');

        $registration = Registration::query()
            ->where('event_id', $event->id)
            ->where('user_id', $student->id)
            ->firstOrFail();

        $this->assertSame(RegistrationStatus::Waitlisted, $registration->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'registration.waitlisted']);
    }

    public function test_students_can_cancel_before_the_registration_deadline(): void
    {
        $student = User::factory()->student()->create();
        $event = $this->openEvent();
        $registration = Registration::factory()->create([
            'event_id' => $event->id,
            'user_id' => $student->id,
        ]);

        $this->actingAs($student);

        Livewire::test('pages::events.show', ['event' => $event])->call('cancel');

        $this->assertSame(RegistrationStatus::Cancelled, $registration->refresh()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'registration.cancelled']);
    }

    public function test_cancellation_is_blocked_after_the_deadline(): void
    {
        $student = User::factory()->student()->create();
        $event = Event::factory()->published()->create([
            'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(2)->addHours(2),
            'registration_deadline' => now()->subHour(),
        ]);
        $registration = Registration::factory()->create([
            'event_id' => $event->id,
            'user_id' => $student->id,
        ]);

        $this->actingAs($student);

        Livewire::test('pages::events.show', ['event' => $event])->call('cancel');

        $this->assertSame(RegistrationStatus::Registered, $registration->refresh()->status);
    }

    public function test_checked_in_registrations_cannot_be_cancelled(): void
    {
        $student = User::factory()->student()->create();
        $event = $this->openEvent();
        $registration = Registration::factory()->checkedIn()->create([
            'event_id' => $event->id,
            'user_id' => $student->id,
        ]);

        $this->actingAs($student);

        Livewire::test('pages::events.show', ['event' => $event])->call('cancel');

        $this->assertSame(RegistrationStatus::CheckedIn, $registration->refresh()->status);
    }

    public function test_students_can_browse_published_events(): void
    {
        $student = User::factory()->student()->create();
        $event = $this->openEvent();

        $this->actingAs($student)
            ->get(route('events.browse'))
            ->assertOk()
            ->assertSee($event->title)
            ->assertSee(route('events.show', $event), escape: false);
    }

    public function test_event_details_send_unregistered_students_to_the_scan_page(): void
    {
        $student = User::factory()->student()->create();
        $event = $this->openEvent();

        $this->actingAs($student)
            ->get(route('events.show', $event))
            ->assertOk()
            ->assertSee(route('events.scan', $event), escape: false);

        $this->actingAs($student)
            ->get(route('events.scan', $event))
            ->assertOk()
            ->assertSee($event->title)
            ->assertSee('Scan QR code');
    }

    public function test_students_can_view_their_registrations(): void
    {
        $student = User::factory()->student()->create();
        $event = $this->openEvent();
        Registration::factory()->create([
            'event_id' => $event->id,
            'user_id' => $student->id,
        ]);

        $this->actingAs($student)
            ->get(route('registrations.index'))
            ->assertOk()
            ->assertSee($event->title)
            ->assertSee(route('events.scan', $event), escape: false);
    }

    public function test_a_cancelled_student_can_register_again_while_registration_is_open(): void
    {
        $student = User::factory()->student()->create();
        $event = $this->openEvent();
        $registration = Registration::factory()->cancelled()->create([
            'event_id' => $event->id,
            'user_id' => $student->id,
        ]);

        $this->actingAs($student);

        Livewire::test('pages::events.show', ['event' => $event])->call('register');

        $registration->refresh();

        $this->assertSame(RegistrationStatus::Registered, $registration->status);
        $this->assertNull($registration->checked_in_at);
        $this->assertSame(1, Registration::query()->where('event_id', $event->id)->count());
    }

    public function test_my_registrations_are_paginated_ten_per_page(): void
    {
        $student = User::factory()->student()->create();

        foreach (range(1, 11) as $number) {
            [$label, $title] = match ($number) {
                1 => ['Alpha', 'First Registration Event'],
                11 => ['Omega', 'Last Registration Event'],
                default => ["Filler {$number}", "Filler Registration Event {$number}"],
            };

            $event = Event::factory()->published()->create([
                'title' => $title,
            ]);

            Registration::factory()->create([
                'event_id' => $event->id,
                'user_id' => $student->id,
                'registered_at' => now()->subHours(12 - $number),
            ]);
        }

        $this->actingAs($student);

        Livewire::test('pages::registrations.index')
            ->assertSee('Last Registration Event')
            ->assertDontSee('First Registration Event')
            ->call('gotoPage', 2)
            ->assertSee('First Registration Event')
            ->assertDontSee('Last Registration Event');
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
}
