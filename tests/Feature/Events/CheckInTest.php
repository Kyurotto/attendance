<?php

namespace Tests\Feature\Events;

use App\Enums\RegistrationStatus;
use App\Models\Event;
use App\Models\Registration;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

class CheckInTest extends TestCase
{
    use RefreshDatabase;

    public function test_assigned_officers_can_check_in_attendees_by_qr(): void
    {
        $event = $this->liveEvent();
        $officer = $this->assignOfficer($event);
        $registration = $this->registrationFor($event);

        $this->actingAs($officer);

        Livewire::test('pages::events.attendees', ['event' => $event])
            ->call('checkInByToken', $registration->qrUrl())
            ->assertSet('scanVariant', 'success');

        $registration->refresh();

        $this->assertSame(RegistrationStatus::CheckedIn, $registration->status);
        $this->assertSame($officer->id, $registration->checked_in_by);
        $this->assertSame('qr', $registration->check_in_method);
        $this->assertNotNull($registration->checked_in_at);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'registration.checked_in',
            'auditable_id' => $registration->id,
        ]);
    }

    public function test_officers_can_scan_a_raw_token(): void
    {
        $event = $this->liveEvent();
        $officer = $this->assignOfficer($event);
        $registration = $this->registrationFor($event);

        $this->actingAs($officer);

        Livewire::test('pages::events.attendees', ['event' => $event])
            ->call('checkInByToken', $registration->qr_token)
            ->assertSet('scanVariant', 'success');

        $this->assertSame(RegistrationStatus::CheckedIn, $registration->refresh()->status);
    }

    public function test_officers_not_assigned_to_the_event_cannot_manage_attendance(): void
    {
        $event = $this->liveEvent();
        $officer = User::factory()->officer()->create();
        $registration = $this->registrationFor($event);

        $this->actingAs($officer)
            ->get(route('events.attendees', $event))
            ->assertForbidden();

        $this->actingAs($officer)
            ->get(route('checkin.show', $registration->qr_token))
            ->assertForbidden();
    }

    public function test_the_organizer_can_manage_attendance(): void
    {
        $event = $this->liveEvent();
        $registration = $this->registrationFor($event);

        $this->actingAs($event->organizer)
            ->get(route('events.attendees', $event))
            ->assertOk();
    }

    public function test_tickets_from_another_event_are_rejected(): void
    {
        $event = $this->liveEvent();
        $officer = $this->assignOfficer($event);
        $otherRegistration = $this->registrationFor($this->liveEvent());

        $this->actingAs($officer);

        Livewire::test('pages::events.attendees', ['event' => $event])
            ->call('checkInByToken', $otherRegistration->qrUrl())
            ->assertSet('scanVariant', 'danger');

        $this->assertSame(RegistrationStatus::Registered, $otherRegistration->refresh()->status);
    }

    public function test_waitlisted_tickets_cannot_be_checked_in(): void
    {
        $event = $this->liveEvent();
        $officer = $this->assignOfficer($event);
        $registration = Registration::factory()->waitlisted()->create(['event_id' => $event->id]);

        $this->actingAs($officer);

        Livewire::test('pages::events.attendees', ['event' => $event])
            ->call('checkInByToken', $registration->qrUrl())
            ->assertSet('scanVariant', 'danger');

        $this->assertSame(RegistrationStatus::Waitlisted, $registration->refresh()->status);
    }

    public function test_qr_scans_are_rejected_outside_the_check_in_window(): void
    {
        $event = Event::factory()->published()->create([
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHours(2),
            'registration_deadline' => now()->addHours(12),
        ]);
        $officer = $this->assignOfficer($event);
        $registration = $this->registrationFor($event);

        $this->actingAs($officer);

        Livewire::test('pages::events.attendees', ['event' => $event])
            ->call('checkInByToken', $registration->qrUrl())
            ->assertSet('scanVariant', 'danger');

        $this->assertSame(RegistrationStatus::Registered, $registration->refresh()->status);
    }

    public function test_manual_override_requires_a_reason_and_records_it(): void
    {
        $event = Event::factory()->published()->create([
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHours(2),
            'registration_deadline' => now()->addHours(12),
        ]);
        $officer = $this->assignOfficer($event);
        $registration = $this->registrationFor($event);

        $this->actingAs($officer);

        Livewire::test('pages::events.attendees', ['event' => $event])
            ->call('manualCheckIn', $registration->id)
            ->assertSet('overrideId', $registration->id)
            ->set('overrideReason', 'ab')
            ->call('confirmOverride')
            ->assertHasErrors(['overrideReason' => 'min'])
            ->set('overrideReason', 'Student arrived late from another class.')
            ->call('confirmOverride');

        $registration->refresh();

        $this->assertSame(RegistrationStatus::CheckedIn, $registration->status);
        $this->assertSame('manual', $registration->check_in_method);
        $this->assertSame('Student arrived late from another class.', $registration->notes);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'registration.checked_in',
            'auditable_id' => $registration->id,
        ]);
    }

    public function test_second_scan_times_out_and_preserves_first_check_in_time(): void
    {
        $event = $this->liveEvent();
        $officer = $this->assignOfficer($event);
        $registration = Registration::factory()->checkedIn()->create([
            'event_id' => $event->id,
            'checked_in_at' => now()->subMinutes(15),
        ]);
        $original = $registration->checked_in_at;

        $this->actingAs($officer);

        Livewire::test('pages::events.attendees', ['event' => $event])
            ->call('checkInByToken', $registration->qrUrl())
            ->assertSet('scanVariant', 'success');

        $registration->refresh();
        $this->assertEquals($original, $registration->checked_in_at);
        $this->assertNotNull($registration->checked_out_at);

        Livewire::test('pages::events.attendees', ['event' => $event])
            ->call('checkInByToken', $registration->qrUrl())
            ->assertSet('scanVariant', 'warning');
    }

    public function test_officers_can_check_in_walk_ins_by_student_number(): void
    {
        $event = $this->liveEvent();
        $officer = $this->assignOfficer($event);
        $student = User::factory()->student()->create(['name' => 'Walk In Student']);
        Student::factory()->forUser($student)->create(['student_no' => '2026-00001']);

        $this->actingAs($officer);

        Livewire::test('pages::events.attendees', ['event' => $event])
            ->set('walkInStudentNo', '2026-00001')
            ->call('addWalkIn')
            ->assertSet('walkInStudentNo', '');

        $registration = Registration::query()
            ->where('event_id', $event->id)
            ->where('user_id', $student->id)
            ->firstOrFail();

        $this->assertSame(RegistrationStatus::CheckedIn, $registration->status);
        $this->assertSame('manual', $registration->check_in_method);
        $this->assertSame($officer->id, $registration->checked_in_by);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'registration.walk_in',
            'auditable_id' => $registration->id,
        ]);
    }

    public function test_walk_ins_require_an_active_student(): void
    {
        $event = $this->liveEvent();
        $officer = $this->assignOfficer($event);
        $inactive = User::factory()->student()->inactive()->create();
        Student::factory()->forUser($inactive)->create(['student_no' => '2026-00002']);

        $this->actingAs($officer);

        Livewire::test('pages::events.attendees', ['event' => $event])
            ->set('walkInStudentNo', '9999-99999')
            ->call('addWalkIn');

        Livewire::test('pages::events.attendees', ['event' => $event])
            ->set('walkInStudentNo', '2026-00002')
            ->call('addWalkIn');

        $this->assertSame(0, Registration::query()->where('event_id', $event->id)->count());
    }

    public function test_walk_ins_are_blocked_when_the_event_is_full(): void
    {
        $event = $this->liveEvent(maxParticipants: 1);
        $officer = $this->assignOfficer($event);
        $this->registrationFor($event);

        $student = User::factory()->student()->create();
        Student::factory()->forUser($student)->create(['student_no' => '2026-00003']);

        $this->actingAs($officer);

        Livewire::test('pages::events.attendees', ['event' => $event])
            ->set('walkInStudentNo', '2026-00003')
            ->call('addWalkIn');

        $this->assertDatabaseMissing('registrations', ['user_id' => $student->id]);
    }

    public function test_an_existing_registration_can_be_checked_in_even_when_full(): void
    {
        Carbon::setTestNow('2026-12-14 07:30:00');

        $event = $this->liveEvent(maxParticipants: 1);
        $officer = $this->assignOfficer($event);
        $registration = $this->registrationFor($event);

        $this->actingAs($officer);

        Livewire::test('pages::events.attendees', ['event' => $event])
            ->call('manualCheckIn', $registration->id);

        $this->assertSame(RegistrationStatus::CheckedIn, $registration->refresh()->status);
    }

    public function test_officers_can_promote_waitlisted_attendees(): void
    {
        $event = $this->liveEvent();
        $officer = $this->assignOfficer($event);
        $registration = Registration::factory()->waitlisted()->create(['event_id' => $event->id]);

        $this->actingAs($officer);

        Livewire::test('pages::events.attendees', ['event' => $event])
            ->call('promote', $registration->id)
            ->assertHasNoErrors();

        $this->assertSame(RegistrationStatus::Registered, $registration->refresh()->status);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'registration.promoted',
            'auditable_id' => $registration->id,
        ]);
    }

    public function test_waitlisted_attendees_cannot_be_promoted_into_a_full_event(): void
    {
        $event = $this->liveEvent(maxParticipants: 1);
        $officer = $this->assignOfficer($event);
        $this->registrationFor($event);
        $waitlisted = Registration::factory()->waitlisted()->create(['event_id' => $event->id]);

        $this->actingAs($officer);

        Livewire::test('pages::events.attendees', ['event' => $event])
            ->call('promote', $waitlisted->id);

        $this->assertSame(RegistrationStatus::Waitlisted, $waitlisted->refresh()->status);
    }

    public function test_the_check_in_page_confirms_attendance(): void
    {
        $event = $this->liveEvent();
        $officer = $this->assignOfficer($event);
        $registration = $this->registrationFor($event);

        $this->actingAs($officer)
            ->get(route('checkin.show', $registration->qr_token))
            ->assertOk();

        Livewire::test('pages::checkin.show', ['token' => $registration->qr_token])
            ->call('checkIn')
            ->assertHasNoErrors();

        $this->assertSame(RegistrationStatus::CheckedIn, $registration->refresh()->status);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'registration.checked_in',
            'auditable_id' => $registration->id,
        ]);
    }

    public function test_the_check_in_page_rejects_unknown_tokens(): void
    {
        $event = $this->liveEvent();
        $officer = $this->assignOfficer($event);

        $this->actingAs($officer)
            ->get(route('checkin.show', 'not-a-real-token'))
            ->assertNotFound();
    }

    public function test_the_check_in_page_refuses_when_check_in_is_closed(): void
    {
        $event = Event::factory()->published()->create([
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHours(2),
            'registration_deadline' => now()->addHours(12),
        ]);
        $officer = $this->assignOfficer($event);
        $registration = $this->registrationFor($event);

        $this->actingAs($officer)
            ->get(route('checkin.show', $registration->qr_token))
            ->assertOk();

        Livewire::test('pages::checkin.show', ['token' => $registration->qr_token])
            ->call('checkIn');

        $this->assertSame(RegistrationStatus::Registered, $registration->refresh()->status);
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

    private function assignOfficer(Event $event): User
    {
        $officer = User::factory()->officer()->create();

        $event->officers()->attach($officer);

        return $officer;
    }

    private function registrationFor(Event $event): Registration
    {
        return Registration::factory()->create(['event_id' => $event->id]);
    }
}
