<?php

namespace Tests\Feature\Events;

use App\Enums\RegistrationStatus;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\EventSession;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;
use Tests\TestCase;

class SelfCheckInTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_student_checks_in_by_scanning_the_event_qr(): void
    {
        Carbon::setTestNow('2026-12-14 07:30:00');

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
        $this->assertDatabaseHas('attendance_entries', [
            'event_id' => $event->id,
            'registration_id' => $registration->id,
            'period' => 'morning',
            'timed_out_at' => null,
        ]);
    }

    public function test_an_early_time_in_is_marked_early(): void
    {
        Carbon::setTestNow('2026-12-14 06:00:00');

        $event = $this->liveEvent();
        $student = User::factory()->student()->create();
        $registration = Registration::factory()->create([
            'event_id' => $event->id,
            'user_id' => $student->id,
        ]);

        $entry = $registration->attendanceEntries()->create([
            'event_id' => $event->id,
            'period' => 'morning',
            'timed_in_at' => now(),
            'timed_in_by' => $student->id,
        ]);

        $this->assertTrue($entry->fresh()->isEarly());
        $this->assertFalse($entry->fresh()->isLate());
    }

    public function test_scanning_the_event_qr_again_times_the_student_out(): void
    {
        Carbon::setTestNow('2026-12-14 07:30:00');

        $event = $this->liveEvent();
        $student = User::factory()->student()->create();
        $registration = Registration::factory()->create([
            'event_id' => $event->id,
            'user_id' => $student->id,
        ]);

        $this->actingAs($student)->get($this->checkInUrl($event))->assertOk();

        Carbon::setTestNow('2026-12-14 11:45:00');

        $this->actingAs($student)
            ->get($this->checkInUrl($event))
            ->assertOk()
            ->assertSee('Time out recorded');

        $registration->refresh();

        $this->assertSame(RegistrationStatus::CheckedIn, $registration->status);
        $this->assertNotNull($registration->checked_out_at);
        $this->assertNotNull($registration->attendanceEntries()->firstOrFail()->timed_out_at);
        $this->assertSame($student->id, $registration->checked_out_by);
        $this->assertSame(1, AuditLog::query()
            ->where('action', 'registration.checked_in')
            ->where('auditable_id', $registration->id)
            ->count());
        $this->assertSame(1, AuditLog::query()
            ->where('action', 'registration.checked_out')
            ->where('auditable_id', $registration->id)
            ->count());
    }

    public function test_a_third_scan_reports_already_timed_out(): void
    {
        Carbon::setTestNow('2026-12-14 07:30:00');

        $event = $this->liveEvent();
        $student = User::factory()->student()->create();
        $registration = Registration::factory()->create([
            'event_id' => $event->id,
            'user_id' => $student->id,
        ]);

        $this->actingAs($student)->get($this->checkInUrl($event))->assertOk();

        Carbon::setTestNow('2026-12-14 11:45:00');

        $this->actingAs($student)->get($this->checkInUrl($event))->assertOk();

        $timedOutAt = $registration->refresh()->checked_out_at;

        $this->actingAs($student)
            ->get($this->checkInUrl($event))
            ->assertOk()
            ->assertSee('Already timed out');

        $this->assertTrue($timedOutAt->equalTo($registration->refresh()->checked_out_at));
        $this->assertSame(1, AuditLog::query()
            ->where('action', 'registration.checked_out')
            ->where('auditable_id', $registration->id)
            ->count());
    }

    public function test_scanning_a_session_qr_again_times_the_student_out_of_that_session(): void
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

        $this->actingAs($student)->get($this->checkInUrl($event, $session))->assertOk();

        $this->actingAs($student)
            ->get($this->checkInUrl($event, $session))
            ->assertOk()
            ->assertSee('Time out recorded');

        $attendance = $registration->sessionAttendance()->firstOrFail();

        $this->assertNotNull($attendance->checked_out_at);
        $this->assertSame($student->id, $attendance->checked_out_by);
        $this->assertNotNull($registration->refresh()->checked_out_at);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'registration.checked_out',
            'auditable_id' => $registration->id,
        ]);
    }

    public function test_students_without_a_registration_are_checked_in_as_walk_ins(): void
    {
        Carbon::setTestNow('2026-12-14 07:30:00');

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
        Carbon::setTestNow('2026-12-14 07:30:00');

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
        Carbon::setTestNow('2026-12-14 07:30:00');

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
            ->assertSet('status', 'error')
            ->assertSee('Time in for')
            ->assertSee($event->attendanceWindows('in')[0]['opens']->format('M j, g:i A'));

        $this->assertSame(RegistrationStatus::Registered, $registration->refresh()->status);
    }

    public function test_a_scan_after_the_morning_time_in_window_is_recorded_as_late(): void
    {
        Carbon::setTestNow('2026-12-14 09:00:00');

        $event = $this->liveEvent();
        $student = User::factory()->student()->create();
        $registration = Registration::factory()->create([
            'event_id' => $event->id,
            'user_id' => $student->id,
        ]);

        Livewire::actingAs($student)
            ->test('pages::checkin.event', ['event' => $event])
            ->assertSet('status', 'success')
            ->assertSee('timed in late for the morning');

        $this->assertSame(RegistrationStatus::CheckedIn, $registration->refresh()->status);

        $entry = $registration->attendanceEntries()->firstOrFail();

        $this->assertSame('morning', $entry->period);
        $this->assertTrue($entry->isLate());
    }

    public function test_a_scan_after_the_last_window_reports_that_attendance_closed(): void
    {
        Carbon::setTestNow('2026-12-14 18:00:00');

        $event = Event::factory()->published()->create([
            'starts_at' => now()->setTime(12, 0),
            'ends_at' => now()->setTime(16, 0),
        ]);

        $student = User::factory()->student()->create();
        Registration::factory()->create([
            'event_id' => $event->id,
            'user_id' => $student->id,
        ]);

        Livewire::actingAs($student)
            ->test('pages::checkin.event', ['event' => $event])
            ->assertSet('status', 'error')
            ->assertSee('closed Dec 14, 5:00 PM');
    }

    public function test_the_afternoon_scan_times_the_student_in_again(): void
    {
        Carbon::setTestNow('2026-12-14 07:30:00');

        $event = $this->liveEvent();
        $student = User::factory()->student()->create();
        $registration = Registration::factory()->create([
            'event_id' => $event->id,
            'user_id' => $student->id,
        ]);

        $this->actingAs($student)->get($this->checkInUrl($event))->assertOk();

        Carbon::setTestNow('2026-12-14 11:45:00');
        $this->actingAs($student)->get($this->checkInUrl($event))->assertOk();

        Carbon::setTestNow('2026-12-14 13:15:00');

        $this->actingAs($student)
            ->get($this->checkInUrl($event))
            ->assertOk()
            ->assertSee('Attendance recorded');

        $this->assertSame(2, $registration->attendanceEntries()->count());
        $this->assertNull($registration->refresh()->checked_out_at);
    }

    public function test_scan_between_morning_out_and_afternoon_in_does_not_use_late_window(): void
    {
        // Morning in: 07:00-08:30, Morning out: 11:00-12:00, Afternoon in: 13:00-14:00
        Carbon::setTestNow('2026-12-14 07:30:00');

        $event = $this->liveEvent();
        $student = User::factory()->student()->create();
        $registration = Registration::factory()->create([
            'event_id' => $event->id,
            'user_id' => $student->id,
        ]);

        // Morning time in
        $this->actingAs($student)->get($this->checkInUrl($event))->assertOk();

        // Morning time out (in morning out window)
        Carbon::setTestNow('2026-12-14 11:30:00');
        $this->actingAs($student)->get($this->checkInUrl($event))->assertOk();

        // Now scan at 12:30 - BETWEEN morning out (closes 12:00) and afternoon in (opens 13:00)
        // No time-in window open, no time-out window open
        // Should NOT use late morning window since morning is already completed
        // Should show appropriate message about next time-in window (afternoon at 1:00 PM)
        Carbon::setTestNow('2026-12-14 12:30:00');
        $response = $this->actingAs($student)->get($this->checkInUrl($event));

        $response->assertOk();
        $response->assertSee('Time in for'); // Should tell them next window opens at 1:00 PM
        $response->assertDontSee('already timed in and out for the morning');
    }

    public function test_the_event_form_sets_the_attendance_windows_on_create_and_edit(): void
    {
        $organizer = User::factory()->organizer()->create();

        $this->actingAs($organizer);

        Livewire::test('pages::events.form')
            ->assertSee('Attendance windows')
            ->assertSet('morning_time_in_opens', '07:00')
            ->set('title', 'Morning Assembly')
            ->set('venue', 'University Gymnasium')
            ->set('starts_at', '2026-12-14T07:00')
            ->set('ends_at', '2026-12-14T17:00')
            ->set('morning_time_in_opens', '06:30')
            ->call('save')
            ->assertHasNoErrors();

        $event = Event::query()->where('title', 'Morning Assembly')->firstOrFail();

        $this->assertSame('06:30', $event->morning_time_in_opens);
        $this->assertSame('17:00', $event->afternoon_time_out_closes);

        Livewire::test('pages::events.form', ['event' => $event])
            ->assertSet('morning_time_in_opens', '06:30');
    }

    public function test_the_attendee_table_shows_the_morning_and_afternoon_times(): void
    {
        Carbon::setTestNow('2026-12-14 07:30:00');

        $event = $this->liveEvent();
        $student = User::factory()->student()->create();
        Registration::factory()->create([
            'event_id' => $event->id,
            'user_id' => $student->id,
        ]);

        $this->actingAs($student)->get($this->checkInUrl($event))->assertOk();

        Carbon::setTestNow('2026-12-14 11:45:00');
        $this->actingAs($student)->get($this->checkInUrl($event))->assertOk();

        $officer = User::factory()->officer()->create();
        $event->officers()->attach($officer);

        Livewire::actingAs($officer)
            ->test('pages::events.attendees', ['event' => $event])
            ->assertSee('Morning in')
            ->assertSee('Morning out')
            ->assertSee('Afternoon in')
            ->assertSee('Afternoon out')
            ->assertSee('7:30 AM')
            ->assertSee('11:45 AM');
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

    public function test_the_event_page_uses_the_camera_scanner_and_has_no_time_out_button(): void
    {
        Carbon::setTestNow('2026-12-14 07:30:00');

        $event = $this->liveEvent();
        $student = User::factory()->student()->create();
        Registration::factory()->create([
            'event_id' => $event->id,
            'user_id' => $student->id,
        ]);

        $this->actingAs($student)
            ->get(route('events.show', $event))
            ->assertOk()
            ->assertSee('Scan QR code')
            ->assertSee('ticket-qr-reader', escape: false)
            ->assertSee('Attendance windows')
            ->assertDontSee('Check in now')
            ->assertDontSee('signature=', escape: false);
    }

    public function test_the_event_page_keeps_the_scanner_after_a_time_out(): void
    {
        Carbon::setTestNow('2026-12-14 07:30:00');

        $event = $this->liveEvent();
        $student = User::factory()->student()->create();
        $registration = Registration::factory()->create([
            'event_id' => $event->id,
            'user_id' => $student->id,
        ]);

        $this->actingAs($student)->get($this->checkInUrl($event))->assertOk();

        Carbon::setTestNow('2026-12-14 11:45:00');
        $this->actingAs($student)->get($this->checkInUrl($event))->assertOk();

        $this->actingAs($student)
            ->get(route('events.show', $event))
            ->assertOk()
            ->assertSee('Scan QR code')
            ->assertDontSee('signature=', escape: false);

        $this->assertNotNull($registration->refresh()->checked_out_at);
    }

    public function test_the_event_page_still_shows_only_the_scanner_when_the_window_closes(): void
    {
        Carbon::setTestNow('2026-12-14 09:00:00');

        $event = $this->liveEvent();
        $student = User::factory()->student()->create();
        Registration::factory()->create([
            'event_id' => $event->id,
            'user_id' => $student->id,
        ]);

        $this->actingAs($student)
            ->get(route('events.show', $event))
            ->assertOk()
            ->assertSee('Scan QR code')
            ->assertDontSee('Check in now')
            ->assertDontSee('signature=', escape: false);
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
