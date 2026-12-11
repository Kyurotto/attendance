<?php

namespace Tests\Feature\Events;

use App\Enums\RegistrationStatus;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\EventSession;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;
use Tests\TestCase;

class SelfCheckInTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_student_checks_in_by_scanning_the_event_qr(): void
    {
        $event = $this->liveEvent();
        $student = User::factory()->student()->create();
        $registration = Registration::factory()->create([
            'event_id' => $event->id,
            'user_id' => $student->id,
        ]);

        $this->actingAs($student)
            ->get($this->checkInUrl($event))
            ->assertOk()
            ->assertSee('Attendance recorded');

        $registration->refresh();

        $this->assertSame(RegistrationStatus::CheckedIn, $registration->status);
        $this->assertSame($student->id, $registration->checked_in_by);
        $this->assertSame('qr', $registration->check_in_method);
        $this->assertNotNull($registration->checked_in_at);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'registration.checked_in',
            'auditable_id' => $registration->id,
        ]);
    }

    public function test_scanning_the_same_qr_twice_reports_it_already(): void
    {
        $event = $this->liveEvent();
        $student = User::factory()->student()->create();
        $registration = Registration::factory()->create([
            'event_id' => $event->id,
            'user_id' => $student->id,
        ]);

        $this->actingAs($student)->get($this->checkInUrl($event))->assertOk();

        $this->actingAs($student)
            ->get($this->checkInUrl($event))
            ->assertOk()
            ->assertSee('Already checked in');

        $this->assertSame(RegistrationStatus::CheckedIn, $registration->refresh()->status);
        $this->assertSame(1, AuditLog::query()
            ->where('action', 'registration.checked_in')
            ->where('auditable_id', $registration->id)
            ->count());
    }

    public function test_students_without_a_registration_are_checked_in_as_walk_ins(): void
    {
        $event = $this->liveEvent();
        $student = User::factory()->student()->create();

        $this->actingAs($student)->get($this->checkInUrl($event))->assertOk();

        $registration = $event->registrations()->where('user_id', $student->id)->first();

        $this->assertNotNull($registration);
        $this->assertSame(RegistrationStatus::CheckedIn, $registration->status);
        $this->assertSame($student->id, $registration->checked_in_by);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'registration.walk_in',
            'auditable_id' => $registration->id,
        ]);
    }

    public function test_a_full_event_does_not_accept_walk_ins_from_the_qr(): void
    {
        $event = $this->liveEvent(maxParticipants: 1);
        Registration::factory()->create(['event_id' => $event->id]);

        $student = User::factory()->student()->create();

        $this->actingAs($student)->get($this->checkInUrl($event))->assertOk();

        Livewire::test('pages::checkin.event', ['event' => $event])
            ->assertSet('status', 'error');

        $this->assertNull($event->registrations()->where('user_id', $student->id)->first());
    }

    public function test_a_session_qr_checks_the_student_into_that_session(): void
    {
        $event = $this->liveEvent();
        $session = EventSession::factory()->for($event)->create([
            'starts_at' => now()->subMinutes(10),
            'ends_at' => now()->addHours(2),
        ]);

        $student = User::factory()->student()->create();
        $registration = Registration::factory()->create([
            'event_id' => $event->id,
            'user_id' => $student->id,
        ]);

        $this->actingAs($student)
            ->get($this->checkInUrl($event, $session))
            ->assertOk()
            ->assertSee('Attendance recorded');

        $this->assertDatabaseHas('session_attendances', [
            'event_session_id' => $session->id,
            'registration_id' => $registration->id,
        ]);
        $this->assertSame(RegistrationStatus::CheckedIn, $registration->refresh()->status);
    }

    public function test_the_check_in_link_requires_a_valid_signature(): void
    {
        $event = $this->liveEvent();
        $student = User::factory()->student()->create();

        $this->actingAs($student)
            ->get(route('checkin.event', ['event' => $event]))
            ->assertForbidden();
    }

    public function test_check_in_is_refused_when_the_window_is_closed(): void
    {
        $event = Event::factory()->published()->create([
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHours(2),
            'registration_deadline' => now()->addHours(12),
        ]);

        $student = User::factory()->student()->create();
        $registration = Registration::factory()->create([
            'event_id' => $event->id,
            'user_id' => $student->id,
        ]);

        $this->actingAs($student)->get($this->checkInUrl($event))->assertOk();

        Livewire::test('pages::checkin.event', ['event' => $event])
            ->assertSet('status', 'error');

        $this->assertSame(RegistrationStatus::Registered, $registration->refresh()->status);
    }

    public function test_the_attendees_page_renders_the_signed_student_qr_link(): void
    {
        $event = $this->liveEvent();
        $officer = User::factory()->officer()->create();
        $event->officers()->attach($officer);

        $this->actingAs($officer);

        Livewire::test('pages::events.attendees', ['event' => $event])
            ->assertSee(route('checkin.event', ['event' => $event]), escape: false)
            ->assertSee('signature=', escape: false);
    }

    private function checkInUrl(Event $event, ?EventSession $session = null): string
    {
        $parameters = ['event' => $event->id];

        if ($session !== null) {
            $parameters['session'] = $session->id;
        }

        return URL::temporarySignedRoute('checkin.event', now()->addHours(2), $parameters);
    }

    /**
     * A published event whose check-in window is currently open.
     */
    private function liveEvent(int $maxParticipants = 100): Event
    {
        return Event::factory()->published()->create([
            'starts_at' => now()->subMinutes(30),
            'ends_at' => now()->addHours(2),
            'registration_deadline' => now()->subHours(2),
            'max_participants' => $maxParticipants,
        ]);
    }
}
