<?php

namespace Tests\Feature\Events;

use App\Enums\RegistrationStatus;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\EventSession;
use App\Models\Registration;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

class SessionCheckInTest extends TestCase
{
    use RefreshDatabase;

    public function test_scanning_into_a_session_records_attendance_and_marks_the_registration(): void
    {
        $event = $this->liveEvent();
        $officer = $this->assignOfficer($event);
        $session = EventSession::factory()->for($event)->create([
            'title' => 'Day 1 keynote',
            'starts_at' => now()->subMinutes(30),
            'ends_at' => now()->addHour(),
        ]);
        $registration = $this->registrationFor($event);

        $this->actingAs($officer);

        Livewire::test('pages::events.attendees', ['event' => $event])
            ->assertSet('sessionId', $session->id)
            ->call('checkInByToken', $registration->qrUrl())
            ->assertSet('scanVariant', 'success');

        $registration->refresh();

        $this->assertSame(RegistrationStatus::CheckedIn, $registration->status);
        $this->assertSame($officer->id, $registration->checked_in_by);
        $this->assertDatabaseHas('session_attendances', [
            'event_session_id' => $session->id,
            'registration_id' => $registration->id,
            'checked_in_by' => $officer->id,
            'check_in_method' => 'qr',
        ]);

        $log = AuditLog::query()
            ->where('action', 'registration.checked_in')
            ->where('auditable_id', $registration->id)
            ->firstOrFail();

        $this->assertSame($session->id, $log->meta['session_id'] ?? null);
    }

    public function test_scanning_the_same_session_twice_times_out_then_warns_on_duplicate(): void
    {
        $event = $this->liveEvent();
        $officer = $this->assignOfficer($event);
        $session = $this->openSession($event);
        $registration = $this->registrationFor($event);

        $this->actingAs($officer);

        Livewire::test('pages::events.attendees', ['event' => $event])
            ->call('checkInByToken', $registration->qrUrl())
            ->assertSet('scanVariant', 'success')
            ->call('checkInByToken', $registration->qrUrl())
            ->assertSet('scanVariant', 'success')
            ->call('checkInByToken', $registration->qrUrl())
            ->assertSet('scanVariant', 'warning');

        $this->assertSame(1, $registration->sessionAttendance()->count());
        $this->assertNotNull($registration->sessionAttendance()->first()->checked_out_at);
    }

    public function test_an_attendee_can_be_checked_into_a_second_session(): void
    {
        $event = $this->liveEvent();
        $officer = $this->assignOfficer($event);
        $first = $this->openSession($event, 'Morning track');
        $second = $this->openSession($event, 'Afternoon track', sortOrder: 2);
        $registration = $this->registrationFor($event);

        $this->actingAs($officer);

        Livewire::test('pages::events.attendees', ['event' => $event])
            ->call('checkInByToken', $registration->qrUrl())
            ->set('sessionId', $second->id)
            ->call('checkInByToken', $registration->qrUrl())
            ->assertSet('scanVariant', 'success');

        $this->assertSame([$first->id, $second->id], $registration->attendedSessionIds());
        $this->assertSame(RegistrationStatus::CheckedIn, $registration->refresh()->status);
    }

    public function test_scans_are_rejected_when_the_selected_session_window_is_closed(): void
    {
        $event = $this->liveEvent();
        $officer = $this->assignOfficer($event);
        $session = EventSession::factory()->for($event)->create([
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHours(2),
        ]);
        $registration = $this->registrationFor($event);

        $this->actingAs($officer);

        Livewire::test('pages::events.attendees', ['event' => $event])
            ->call('checkInByToken', $registration->qrUrl())
            ->assertSet('scanVariant', 'danger');

        $this->assertSame(0, $registration->sessionAttendance()->count());
        $this->assertSame(RegistrationStatus::Registered, $registration->refresh()->status);
        $this->assertTrue($session->exists);
    }

    public function test_a_closed_session_can_be_overridden_with_a_reason(): void
    {
        $event = $this->liveEvent();
        $officer = $this->assignOfficer($event);
        $session = EventSession::factory()->for($event)->create([
            'title' => 'Evening panel',
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHours(2),
        ]);
        $registration = $this->registrationFor($event);

        $this->actingAs($officer);

        Livewire::test('pages::events.attendees', ['event' => $event])
            ->call('manualCheckIn', $registration->id)
            ->assertSet('overrideId', $registration->id)
            ->assertSet('overrideSessionId', $session->id)
            ->set('overrideReason', 'ab')
            ->call('confirmOverride')
            ->assertHasErrors(['overrideReason' => 'min'])
            ->set('overrideReason', 'Attendee was at the clinic queue.')
            ->call('confirmOverride')
            ->assertSet('overrideId', null);

        $attendance = $registration->sessionAttendance()->firstOrFail();

        $this->assertSame($session->id, $attendance->event_session_id);
        $this->assertSame('manual', $attendance->check_in_method);
        $this->assertSame('Attendee was at the clinic queue.', $attendance->notes);
        $this->assertSame(RegistrationStatus::CheckedIn, $registration->refresh()->status);
    }

    public function test_manual_check_in_uses_the_selected_session_without_an_override_when_open(): void
    {
        $event = $this->liveEvent();
        $officer = $this->assignOfficer($event);
        $session = $this->openSession($event, 'Workshop A');
        $registration = $this->registrationFor($event);

        $this->actingAs($officer);

        Livewire::test('pages::events.attendees', ['event' => $event])
            ->call('manualCheckIn', $registration->id)
            ->assertSet('overrideId', null);

        $this->assertDatabaseHas('session_attendances', [
            'event_session_id' => $session->id,
            'registration_id' => $registration->id,
            'check_in_method' => 'manual',
        ]);
    }

    public function test_walk_ins_are_checked_into_the_selected_session(): void
    {
        $event = $this->liveEvent();
        $officer = $this->assignOfficer($event);
        $session = $this->openSession($event, 'Open workshop');
        $student = User::factory()->student()->create();
        Student::factory()->forUser($student)->create(['student_no' => '2026-00011']);

        $this->actingAs($officer);

        Livewire::test('pages::events.attendees', ['event' => $event])
            ->set('walkInStudentNo', '2026-00011')
            ->call('addWalkIn')
            ->assertSet('walkInStudentNo', '');

        $registration = Registration::query()
            ->where('event_id', $event->id)
            ->where('user_id', $student->id)
            ->firstOrFail();

        $this->assertSame(RegistrationStatus::CheckedIn, $registration->status);
        $this->assertDatabaseHas('session_attendances', [
            'event_session_id' => $session->id,
            'registration_id' => $registration->id,
        ]);
    }

    public function test_walk_ins_can_join_a_second_session_without_repeating_the_event_check_in(): void
    {
        $event = $this->liveEvent();
        $officer = $this->assignOfficer($event);
        $first = $this->openSession($event, 'Morning track');
        $second = $this->openSession($event, 'Afternoon track', sortOrder: 2);
        $student = User::factory()->student()->create();
        Student::factory()->forUser($student)->create(['student_no' => '2026-00012']);
        $registration = $this->registrationFor($event, $student);

        $this->actingAs($officer);

        Livewire::test('pages::events.attendees', ['event' => $event])
            ->call('checkInByToken', $registration->qrUrl())
            ->set('sessionId', $second->id)
            ->set('walkInStudentNo', '2026-00012')
            ->call('addWalkIn');

        $this->assertSame([$first->id, $second->id], $registration->attendedSessionIds());
    }

    public function test_certificates_require_every_required_session(): void
    {
        $event = $this->endedEvent();
        $attendee = User::factory()->student()->create();
        $registration = Registration::factory()->checkedIn()->create([
            'event_id' => $event->id,
            'user_id' => $attendee->id,
        ]);

        $first = EventSession::factory()->for($event)->create(['sort_order' => 1]);
        $second = EventSession::factory()->for($event)->create(['sort_order' => 2]);

        $registration->sessionAttendance()->create([
            'event_session_id' => $first->id,
            'checked_in_at' => now(),
        ]);

        $this->actingAs($attendee)
            ->get(route('certificates.download', $registration))
            ->assertForbidden();

        $this->assertFalse($registration->hasCompletedRequiredSessions());

        $registration->sessionAttendance()->create([
            'event_session_id' => $second->id,
            'checked_in_at' => now(),
        ]);

        $this->actingAs($attendee)
            ->get(route('certificates.download', $registration->refresh()))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }

    public function test_optional_sessions_do_not_block_certificates(): void
    {
        $event = $this->endedEvent();
        $attendee = User::factory()->student()->create();
        $registration = Registration::factory()->checkedIn()->create([
            'event_id' => $event->id,
            'user_id' => $attendee->id,
        ]);

        $required = EventSession::factory()->for($event)->create(['sort_order' => 1]);
        EventSession::factory()->optional()->for($event)->create(['sort_order' => 2]);

        $registration->sessionAttendance()->create([
            'event_session_id' => $required->id,
            'checked_in_at' => now(),
        ]);

        $this->assertTrue($registration->hasCompletedRequiredSessions());

        $this->actingAs($attendee)
            ->get(route('certificates.download', $registration))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }

    public function test_events_without_sessions_keep_the_event_level_certificate_rule(): void
    {
        $event = $this->endedEvent();
        $attendee = User::factory()->student()->create();
        $registration = Registration::factory()->checkedIn()->create([
            'event_id' => $event->id,
            'user_id' => $attendee->id,
        ]);

        $this->assertTrue($registration->hasCompletedRequiredSessions());
    }

    public function test_managers_can_create_sessions(): void
    {
        $event = $this->liveEvent();

        $this->actingAs($event->organizer);

        Livewire::test('pages::events.sessions', ['event' => $event])
            ->set('title', 'Opening keynote')
            ->set('startsAt', now()->addHour()->format('Y-m-d\TH:i'))
            ->set('endsAt', now()->addHours(3)->format('Y-m-d\TH:i'))
            ->set('sortOrder', 3)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('event_sessions', [
            'event_id' => $event->id,
            'title' => 'Opening keynote',
            'is_required' => true,
            'sort_order' => 3,
        ]);

        $this->assertDatabaseHas('audit_logs', ['action' => 'event.session.saved']);
    }

    public function test_sessions_require_a_title_and_a_valid_window(): void
    {
        $event = $this->liveEvent();

        $this->actingAs($event->organizer);

        Livewire::test('pages::events.sessions', ['event' => $event])
            ->set('title', '')
            ->call('save')
            ->assertHasErrors(['title' => 'required']);

        Livewire::test('pages::events.sessions', ['event' => $event])
            ->set('title', 'Broken window')
            ->set('startsAt', now()->addHours(3)->format('Y-m-d\TH:i'))
            ->set('endsAt', now()->addHour()->format('Y-m-d\TH:i'))
            ->call('save')
            ->assertHasErrors(['endsAt' => 'after_or_equal']);
    }

    public function test_managers_can_edit_and_delete_sessions(): void
    {
        $event = $this->liveEvent();
        $session = EventSession::factory()->for($event)->create([
            'title' => 'Old title',
            'starts_at' => now()->addHour(),
            'ends_at' => now()->addHours(2),
        ]);

        $this->actingAs($event->organizer);

        Livewire::test('pages::events.sessions', ['event' => $event])
            ->call('edit', $session->id)
            ->assertSet('title', 'Old title')
            ->set('title', 'New title')
            ->set('isRequired', false)
            ->call('save')
            ->assertHasNoErrors();

        $session->refresh();

        $this->assertSame('New title', $session->title);
        $this->assertFalse($session->is_required);

        Livewire::test('pages::events.sessions', ['event' => $event])
            ->call('delete', $session->id);

        $this->assertDatabaseMissing('event_sessions', ['id' => $session->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'event.session.deleted']);
    }

    public function test_officers_cannot_manage_sessions(): void
    {
        $event = $this->liveEvent();
        $officer = $this->assignOfficer($event);

        $this->actingAs($officer)
            ->get(route('events.sessions', $event))
            ->assertForbidden();

        $this->assertDatabaseCount('event_sessions', 0);
    }

    public function test_the_attendees_page_defaults_to_the_open_session(): void
    {
        $event = $this->liveEvent();
        $this->assignOfficer($event);

        EventSession::factory()->for($event)->create([
            'title' => 'Tomorrow panel',
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHour(),
            'sort_order' => 1,
        ]);

        $open = $this->openSession($event, 'Morning keynote', sortOrder: 2);

        $this->actingAs($event->organizer);

        Livewire::test('pages::events.attendees', ['event' => $event])
            ->assertSet('sessionId', $open->id);
    }

    public function test_the_direct_check_in_page_records_into_the_selected_session(): void
    {
        $event = $this->liveEvent();
        $officer = $this->assignOfficer($event);
        $session = $this->openSession($event, 'Workshop B');
        $registration = $this->registrationFor($event);

        $this->actingAs($officer)
            ->get(route('checkin.show', $registration->qr_token))
            ->assertOk()
            ->assertSee('Workshop B');

        Livewire::test('pages::checkin.show', ['token' => $registration->qr_token])
            ->assertSet('sessionId', $session->id)
            ->call('checkIn')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('session_attendances', [
            'event_session_id' => $session->id,
            'registration_id' => $registration->id,
            'check_in_method' => 'qr',
        ]);

        $this->assertSame(RegistrationStatus::CheckedIn, $registration->refresh()->status);
    }

    public function test_the_event_page_lists_its_sessions(): void
    {
        $event = $this->liveEvent();
        EventSession::factory()->for($event)->create([
            'title' => 'Grand finals',
            'starts_at' => now()->subMinutes(30),
            'ends_at' => now()->addHour(),
        ]);

        $this->actingAs($event->organizer)
            ->get(route('events.show', $event))
            ->assertOk()
            ->assertSee('Grand finals')
            ->assertSee(route('events.sessions', $event));
    }

    public function test_insights_show_per_session_totals(): void
    {
        $event = $this->liveEvent();
        $session = $this->openSession($event, 'Breakout session');
        $registration = $this->registrationFor($event);
        $registration->sessionAttendance()->create([
            'event_session_id' => $session->id,
            'checked_in_at' => now(),
        ]);

        $this->actingAs($event->organizer)
            ->get(route('events.insights', $event))
            ->assertOk()
            ->assertSee('Breakout session')
            ->assertSee('By session');
    }

    public function test_a_session_without_an_end_time_closes_four_hours_after_it_starts(): void
    {
        $session = EventSession::factory()->make([
            'starts_at' => Carbon::parse('2026-05-01 09:00:00'),
            'ends_at' => null,
        ]);

        $this->assertEquals('2026-05-01 08:00:00', $session->checkInOpensAt()->format('Y-m-d H:i:s'));
        $this->assertEquals('2026-05-01 13:00:00', $session->checkInClosesAt()->format('Y-m-d H:i:s'));
    }

    /**
     * A published event whose event-level check-in window is open.
     */
    private function liveEvent(): Event
    {
        return Event::factory()->published()->create([
            'starts_at' => now()->subMinutes(30),
            'ends_at' => now()->addHours(2),
            'registration_deadline' => now()->subHours(2),
            'max_participants' => 100,
        ]);
    }

    private function endedEvent(): Event
    {
        return Event::factory()->published()->create([
            'starts_at' => now()->subDays(2),
            'ends_at' => now()->subDay(),
            'registration_deadline' => now()->subDays(3),
        ]);
    }

    private function openSession(Event $event, string $title = 'Main session', int $sortOrder = 1): EventSession
    {
        return EventSession::factory()->for($event)->create([
            'title' => $title,
            'starts_at' => now()->subMinutes(30),
            'ends_at' => now()->addHour(),
            'sort_order' => $sortOrder,
        ]);
    }

    private function assignOfficer(Event $event): User
    {
        $officer = User::factory()->officer()->create();

        $event->officers()->attach($officer);

        return $officer;
    }

    private function registrationFor(Event $event, ?User $user = null): Registration
    {
        return Registration::factory()->create([
            'event_id' => $event->id,
            'user_id' => $user?->id ?? User::factory()->student(),
        ]);
    }
}
