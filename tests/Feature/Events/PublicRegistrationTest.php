<?php

namespace Tests\Feature\Events;

use App\Enums\EventRegistrationMode;
use App\Enums\EventStatus;
use App\Enums\RegistrationStatus;
use App\Models\Event;
use App\Models\Registration;
use App\Models\Student;
use App\Models\User;
use App\Notifications\RegistrationConfirmed;
use App\Notifications\RegistrationPending;
use App\Notifications\RegistrationRejected;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\TestCase;

class PublicRegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_public_signup_page_is_reachable_for_a_public_event(): void
    {
        $event = $this->publicEvent();

        $this->get(route('events.join', $event->public_token))
            ->assertOk()
            ->assertSee($event->title);
    }

    public function test_members_only_events_do_not_expose_a_signup_page(): void
    {
        $event = Event::factory()->published()->create([
            'registration_mode' => EventRegistrationMode::Members,
            'public_token' => Event::generatePublicToken(),
        ]);

        $this->get(route('events.join', $event->public_token))->assertNotFound();
    }

    public function test_an_unknown_token_is_not_found(): void
    {
        $this->get(route('events.join', 'not-a-real-token'))->assertNotFound();
    }

    public function test_unpublished_events_cannot_be_joined(): void
    {
        $event = Event::factory()->public()->create(['status' => EventStatus::Draft]);

        $this->get(route('events.join', $event->public_token))->assertNotFound();
    }

    public function test_a_guest_signup_creates_an_account_and_a_registration(): void
    {
        Notification::fake();

        $event = $this->publicEvent();

        Livewire::test('pages::events.join', ['token' => $event->public_token])
            ->set('name', 'Maria Santos')
            ->set('email', 'maria@example.com')
            ->set('student_no', '2026-00042')
            ->set('program', 'BSIT')
            ->set('year_level', 2)
            ->set('password', 'password')
            ->set('password_confirmation', 'password')
            ->call('signUp')
            ->assertHasNoErrors()
            ->assertSet('outcome', 'registered');

        $user = User::query()->where('email', 'maria@example.com')->firstOrFail();
        $registration = $user->registrations()->where('event_id', $event->id)->firstOrFail();

        $this->assertSame(RegistrationStatus::Registered, $registration->status);
        $this->assertSame('2026-00042', $user->student->student_no);
        $this->assertSame('BSIT', $user->student->program);
        $this->assertNull($user->email_verified_at);

        Notification::assertSentTo($user, VerifyEmail::class);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'registration.public',
            'auditable_id' => $registration->id,
        ]);
    }

    public function test_a_public_event_without_capacity_adds_the_signup_to_the_waitlist(): void
    {
        $event = $this->publicEvent(maxParticipants: 1);
        Registration::factory()->create(['event_id' => $event->id]);

        Livewire::test('pages::events.join', ['token' => $event->public_token])
            ->set('name', 'Wait Listed')
            ->set('email', 'waitlist@example.com')
            ->set('student_no', '2026-00043')
            ->set('password', 'password')
            ->set('password_confirmation', 'password')
            ->call('signUp')
            ->assertSet('outcome', 'waitlisted');

        $registration = Registration::query()->where('event_id', $event->id)->latest('id')->firstOrFail();

        $this->assertSame(RegistrationStatus::Waitlisted, $registration->status);
    }

    public function test_approval_mode_creates_a_pending_signup_and_notifies_the_organizer(): void
    {
        Notification::fake();

        $event = $this->publicEvent(mode: EventRegistrationMode::Approval);
        $officer = User::factory()->officer()->create();
        $event->officers()->attach($officer);

        Livewire::test('pages::events.join', ['token' => $event->public_token])
            ->set('name', 'Pending Person')
            ->set('email', 'pending@example.com')
            ->set('student_no', '2026-00044')
            ->set('password', 'password')
            ->set('password_confirmation', 'password')
            ->call('signUp')
            ->assertHasNoErrors()
            ->assertSet('outcome', 'pending');

        $registration = Registration::query()
            ->where('event_id', $event->id)
            ->latest('id')
            ->firstOrFail();

        $this->assertSame(RegistrationStatus::Pending, $registration->status);
        $this->assertFalse($registration->isActive());

        Notification::assertSentTo($event->organizer, RegistrationPending::class);
        Notification::assertSentTo($officer, RegistrationPending::class);
    }

    public function test_pending_signups_do_not_occupy_a_capacity_slot(): void
    {
        $event = $this->publicEvent(maxParticipants: 2);

        Registration::factory()->create(['event_id' => $event->id]);
        Registration::factory()->pending()->create(['event_id' => $event->id]);

        $this->assertTrue($event->hasCapacity());

        Livewire::test('pages::events.join', ['token' => $event->public_token])
            ->set('name', 'New Student')
            ->set('email', 'new@example.com')
            ->set('student_no', '2026-00045')
            ->set('password', 'password')
            ->set('password_confirmation', 'password')
            ->call('signUp')
            ->assertSet('outcome', 'registered');
    }

    public function test_the_same_email_cannot_sign_up_twice(): void
    {
        $event = $this->publicEvent();
        User::factory()->create(['email' => 'taken@example.com']);

        Livewire::test('pages::events.join', ['token' => $event->public_token])
            ->set('name', 'Duplicate')
            ->set('email', 'taken@example.com')
            ->set('student_no', '2026-00046')
            ->set('password', 'password')
            ->set('password_confirmation', 'password')
            ->call('signUp')
            ->assertHasErrors(['email' => 'unique']);

        $this->assertDatabaseCount('registrations', 0);
    }

    public function test_the_same_student_number_cannot_sign_up_twice(): void
    {
        $event = $this->publicEvent();
        $student = Student::factory()->create(['student_no' => '2026-00047']);

        Livewire::test('pages::events.join', ['token' => $event->public_token])
            ->set('name', 'Duplicate')
            ->set('email', 'student-number@example.com')
            ->set('student_no', '2026-00047')
            ->set('password', 'password')
            ->set('password_confirmation', 'password')
            ->call('signUp')
            ->assertHasErrors(['student_no' => 'unique']);

        $this->assertTrue($student->exists);
    }

    public function test_the_password_must_be_confirmed(): void
    {
        $event = $this->publicEvent();

        Livewire::test('pages::events.join', ['token' => $event->public_token])
            ->set('name', 'No Match')
            ->set('email', 'nomatch@example.com')
            ->set('student_no', '2026-00048')
            ->set('password', 'password')
            ->set('password_confirmation', 'different')
            ->call('signUp')
            ->assertHasErrors(['password' => 'confirmed']);
    }

    public function test_the_honeypot_silently_rejects_bots_without_creating_an_account(): void
    {
        $event = $this->publicEvent();

        Livewire::test('pages::events.join', ['token' => $event->public_token])
            ->set('name', 'Spam Bot')
            ->set('email', 'bot@example.com')
            ->set('student_no', '2026-00049')
            ->set('password', 'password')
            ->set('password_confirmation', 'password')
            ->set('website', 'https://spam.example.com')
            ->call('signUp')
            ->assertSet('outcome', 'registered');

        $this->assertDatabaseMissing('users', ['email' => 'bot@example.com']);
        $this->assertDatabaseCount('registrations', 0);
    }

    public function test_signups_are_rejected_once_registration_closes(): void
    {
        $event = $this->publicEvent();
        $event->update(['registration_deadline' => now()->subDay()]);

        Livewire::test('pages::events.join', ['token' => $event->refresh()->public_token])
            ->set('name', 'Too Late')
            ->set('email', 'late@example.com')
            ->set('student_no', '2026-00050')
            ->set('password', 'password')
            ->set('password_confirmation', 'password')
            ->call('signUp')
            ->assertStatus(403);

        $this->assertDatabaseMissing('users', ['email' => 'late@example.com']);
    }

    public function test_managers_can_switch_the_registration_mode_and_a_link_is_created(): void
    {
        $event = Event::factory()->published()->create([
            'registration_mode' => EventRegistrationMode::Members,
            'public_token' => null,
        ]);

        $this->actingAs($event->organizer);

        Livewire::test('pages::events.registration', ['event' => $event])
            ->set('mode', EventRegistrationMode::Approval->value)
            ->call('save')
            ->assertHasNoErrors();

        $event->refresh();

        $this->assertSame(EventRegistrationMode::Approval, $event->registration_mode);
        $this->assertNotNull($event->public_token);
        $this->assertNotNull($event->publicRegistrationUrl());

        $this->assertDatabaseHas('audit_logs', ['action' => 'event.registration.settings']);
    }

    public function test_managers_can_regenerate_the_public_link(): void
    {
        $event = $this->publicEvent();
        $oldToken = $event->public_token;

        $this->actingAs($event->organizer);

        Livewire::test('pages::events.registration', ['event' => $event])
            ->call('regenerate')
            ->assertHasNoErrors();

        $event->refresh();

        $this->assertNotSame($oldToken, $event->public_token);
        $this->get(route('events.join', $oldToken))->assertNotFound();
        $this->get(route('events.join', $event->public_token))->assertOk();

        $this->assertDatabaseHas('audit_logs', ['action' => 'event.registration.regenerated']);
    }

    public function test_officers_cannot_manage_registration_settings(): void
    {
        $event = $this->publicEvent();
        $officer = User::factory()->officer()->create();
        $event->officers()->attach($officer);

        $this->actingAs($officer)
            ->get(route('events.registration', $event))
            ->assertForbidden();
    }

    public function test_officers_can_approve_a_pending_signup(): void
    {
        Notification::fake();

        $event = $this->publicEvent(mode: EventRegistrationMode::Approval);
        $officer = User::factory()->officer()->create();
        $event->officers()->attach($officer);

        $registration = Registration::factory()->pending()->create(['event_id' => $event->id]);

        $this->actingAs($officer);

        Livewire::test('pages::events.attendees', ['event' => $event])
            ->call('approve', $registration->id)
            ->assertHasNoErrors();

        $this->assertSame(RegistrationStatus::Registered, $registration->refresh()->status);
        Notification::assertSentTo($registration->user, RegistrationConfirmed::class);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'registration.approved',
            'auditable_id' => $registration->id,
        ]);
    }

    public function test_approving_a_signup_for_a_full_event_waitlists_it(): void
    {
        $event = $this->publicEvent(mode: EventRegistrationMode::Approval, maxParticipants: 1);
        Registration::factory()->create(['event_id' => $event->id]);
        $registration = Registration::factory()->pending()->create(['event_id' => $event->id]);

        $this->actingAs($event->organizer);

        Livewire::test('pages::events.attendees', ['event' => $event])
            ->call('approve', $registration->id);

        $this->assertSame(RegistrationStatus::Waitlisted, $registration->refresh()->status);
    }

    public function test_rejecting_a_signup_requires_a_reason_and_notifies_the_attendee(): void
    {
        Notification::fake();

        $event = $this->publicEvent(mode: EventRegistrationMode::Approval);
        $registration = Registration::factory()->pending()->create(['event_id' => $event->id]);

        $this->actingAs($event->organizer);

        Livewire::test('pages::events.attendees', ['event' => $event])
            ->call('openReject', $registration->id)
            ->assertSet('rejectId', $registration->id)
            ->set('rejectReason', 'ab')
            ->call('confirmReject')
            ->assertHasErrors(['rejectReason' => 'min'])
            ->set('rejectReason', 'Student number could not be verified.')
            ->call('confirmReject')
            ->assertSet('rejectId', null);

        $registration->refresh();

        $this->assertSame(RegistrationStatus::Rejected, $registration->status);
        $this->assertSame('Student number could not be verified.', $registration->notes);

        Notification::assertSentTo($registration->user, RegistrationRejected::class);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'registration.rejected',
            'auditable_id' => $registration->id,
        ]);
    }

    public function test_the_attendee_list_shows_pending_signups_with_approval_actions(): void
    {
        $event = $this->publicEvent(mode: EventRegistrationMode::Approval);
        Registration::factory()->pending()->create(['event_id' => $event->id]);

        $this->actingAs($event->organizer)
            ->get(route('events.attendees', $event))
            ->assertOk()
            ->assertSee('Pending')
            ->assertSee('Approve')
            ->assertSee('Reject');
    }

    public function test_the_event_form_saves_the_registration_mode(): void
    {
        $organizer = User::factory()->organizer()->create();

        $this->actingAs($organizer);

        Livewire::test('pages::events.form')
            ->set('title', 'Public Workshop')
            ->set('venue', 'Main Auditorium')
            ->set('starts_at', now()->addWeek()->format('Y-m-d\TH:i'))
            ->set('registration_mode', EventRegistrationMode::Public->value)
            ->call('save')
            ->assertHasNoErrors();

        $event = Event::query()->where('title', 'Public Workshop')->firstOrFail();

        $this->assertSame(EventRegistrationMode::Public, $event->registration_mode);
        $this->assertNotNull($event->public_token);
    }

    private function publicEvent(
        int $maxParticipants = 100,
        EventRegistrationMode $mode = EventRegistrationMode::Public,
    ): Event {
        return Event::factory()->published()->create([
            'starts_at' => now()->addDays(2),
            'ends_at' => now()->addDays(2)->addHours(3),
            'registration_deadline' => now()->addDay(),
            'max_participants' => $maxParticipants,
            'registration_mode' => $mode,
            'public_token' => Event::generatePublicToken(),
        ]);
    }
}
