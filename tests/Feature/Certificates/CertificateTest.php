<?php

namespace Tests\Feature\Certificates;

use App\Models\Certificate;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CertificateTest extends TestCase
{
    use RefreshDatabase;

    public function test_checked_in_attendees_can_download_their_certificate_after_the_event_ends(): void
    {
        $event = $this->endedEvent();
        $attendee = User::factory()->student()->create();
        $registration = $this->checkedInRegistration($event, $attendee);

        $this->actingAs($attendee)
            ->get(route('certificates.download', $registration))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf')
            ->assertDownload('certificate-'.$event->slug.'.pdf');

        $certificate = $registration->certificate()->firstOrFail();

        $this->assertMatchesRegularExpression('/^[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}$/', $certificate->verification_code);
        $this->assertNotNull($certificate->issued_at);
    }

    public function test_certificates_are_not_available_before_the_event_ends(): void
    {
        $event = Event::factory()->published()->create([
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addHour(),
            'registration_deadline' => now()->subDay(),
        ]);
        $attendee = User::factory()->student()->create();
        $registration = $this->checkedInRegistration($event, $attendee);

        $this->actingAs($attendee)
            ->get(route('certificates.download', $registration))
            ->assertForbidden();

        $this->assertDatabaseCount('certificates', 0);
    }

    public function test_open_ended_events_unlock_certificates_after_the_check_in_window(): void
    {
        $event = Event::factory()->published()->create([
            'starts_at' => now()->subHours(2),
            'ends_at' => null,
            'registration_deadline' => now()->subDay(),
        ]);
        $attendee = User::factory()->student()->create();
        $registration = $this->checkedInRegistration($event, $attendee);

        $this->actingAs($attendee)
            ->get(route('certificates.download', $registration))
            ->assertForbidden();

        $this->travel(3)->hours();

        $this->actingAs($attendee)
            ->get(route('certificates.download', $registration))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }

    public function test_only_checked_in_attendees_receive_a_certificate(): void
    {
        $event = $this->endedEvent();
        $attendee = User::factory()->student()->create();
        $registration = Registration::factory()->create([
            'event_id' => $event->id,
            'user_id' => $attendee->id,
        ]);

        $this->actingAs($attendee)
            ->get(route('certificates.download', $registration))
            ->assertForbidden();

        $this->assertDatabaseCount('certificates', 0);
    }

    public function test_unrelated_users_cannot_download_a_certificate(): void
    {
        $event = $this->endedEvent();
        $registration = $this->checkedInRegistration($event);

        $this->actingAs(User::factory()->student()->create())
            ->get(route('certificates.download', $registration))
            ->assertForbidden();
    }

    public function test_the_organizer_and_admins_can_download_attendee_certificates(): void
    {
        $event = $this->endedEvent();
        $registration = $this->checkedInRegistration($event);

        $this->actingAs($event->organizer)
            ->get(route('certificates.download', $registration))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('certificates.download', $registration))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');
    }

    public function test_repeated_downloads_reuse_the_same_certificate(): void
    {
        $event = $this->endedEvent();
        $attendee = User::factory()->student()->create();
        $registration = $this->checkedInRegistration($event, $attendee);

        $this->actingAs($attendee)->get(route('certificates.download', $registration))->assertOk();
        $code = $registration->certificate()->firstOrFail()->verification_code;

        $this->actingAs($attendee)->get(route('certificates.download', $registration))->assertOk();

        $this->assertDatabaseCount('certificates', 1);
        $this->assertSame($code, $registration->certificate()->firstOrFail()->verification_code);
    }

    public function test_attendees_see_the_download_link_after_the_event_ends(): void
    {
        $event = $this->endedEvent();
        $attendee = User::factory()->student()->create();
        $this->checkedInRegistration($event, $attendee);

        $this->actingAs($attendee)
            ->get(route('events.show', $event))
            ->assertOk()
            ->assertSee(__('Download certificate'));

        $this->actingAs($attendee)
            ->get(route('registrations.index'))
            ->assertOk()
            ->assertSee(__('Download certificate'));
    }

    public function test_the_attendee_list_shows_a_certificate_action_for_checked_in_attendees(): void
    {
        $event = $this->endedEvent();
        $this->checkedInRegistration($event);

        $this->actingAs($event->organizer)
            ->get(route('events.attendees', $event))
            ->assertOk()
            ->assertSee(__('Certificate'));
    }

    public function test_the_public_verification_page_shows_valid_certificate_details(): void
    {
        $event = $this->endedEvent();
        $attendee = User::factory()->student()->create(['name' => 'Maria Santos']);
        $registration = $this->checkedInRegistration($event, $attendee);
        $certificate = Certificate::factory()->create(['registration_id' => $registration->id]);

        $this->get(route('certificates.verify', $certificate->verification_code))
            ->assertOk()
            ->assertSee(__('Valid certificate'))
            ->assertSee('Maria Santos')
            ->assertSee($event->title)
            ->assertSee($event->organizer->name);
    }

    public function test_the_public_verification_page_rejects_unknown_codes(): void
    {
        $this->get(route('certificates.verify', 'AAAA-BBBB-CCCC'))
            ->assertOk()
            ->assertSee(__('Certificate not found'));
    }

    private function endedEvent(): Event
    {
        return Event::factory()->published()->create([
            'starts_at' => now()->subDays(2),
            'ends_at' => now()->subDay(),
            'registration_deadline' => now()->subDays(3),
        ]);
    }

    private function checkedInRegistration(Event $event, ?User $attendee = null): Registration
    {
        return Registration::factory()->checkedIn()->create([
            'event_id' => $event->id,
            'user_id' => ($attendee ?? User::factory()->student()->create())->id,
        ]);
    }
}
