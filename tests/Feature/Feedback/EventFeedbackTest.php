<?php

namespace Tests\Feature\Feedback;

use App\Models\Event;
use App\Models\EventFeedback;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class EventFeedbackTest extends TestCase
{
    use RefreshDatabase;

    public function test_checked_in_attendees_can_rate_an_event_after_it_ends(): void
    {
        $event = $this->endedEvent();
        $attendee = User::factory()->student()->create();
        $registration = $this->checkedInRegistration($event, $attendee);

        $this->actingAs($attendee);

        Livewire::test('feedback-form', ['registration' => $registration])
            ->assertSet('submitted', false)
            ->set('rating', 4)
            ->set('comment', 'Great speakers and good pacing.')
            ->call('submit')
            ->assertHasNoErrors()
            ->assertSet('submitted', true);

        $this->assertDatabaseHas('event_feedback', [
            'registration_id' => $registration->id,
            'rating' => 4,
            'comment' => 'Great speakers and good pacing.',
        ]);
    }

    public function test_the_written_comment_is_optional(): void
    {
        $event = $this->endedEvent();
        $attendee = User::factory()->student()->create();
        $registration = $this->checkedInRegistration($event, $attendee);

        $this->actingAs($attendee);

        Livewire::test('feedback-form', ['registration' => $registration])
            ->set('rating', 5)
            ->call('submit')
            ->assertHasNoErrors();

        $this->assertNull(EventFeedback::query()->firstOrFail()->comment);
    }

    public function test_a_blank_comment_is_stored_as_null(): void
    {
        $event = $this->endedEvent();
        $attendee = User::factory()->student()->create();
        $registration = $this->checkedInRegistration($event, $attendee);

        $this->actingAs($attendee);

        Livewire::test('feedback-form', ['registration' => $registration])
            ->set('rating', 3)
            ->set('comment', '   ')
            ->call('submit')
            ->assertHasNoErrors();

        $this->assertNull(EventFeedback::query()->firstOrFail()->comment);
    }

    public function test_a_rating_is_required_and_must_be_between_one_and_five(): void
    {
        $event = $this->endedEvent();
        $attendee = User::factory()->student()->create();
        $registration = $this->checkedInRegistration($event, $attendee);

        $this->actingAs($attendee);

        Livewire::test('feedback-form', ['registration' => $registration])
            ->call('submit')
            ->assertHasErrors(['rating']);

        Livewire::test('feedback-form', ['registration' => $registration])
            ->set('rating', 6)
            ->call('submit')
            ->assertHasErrors(['rating']);

        $this->assertDatabaseCount('event_feedback', 0);
    }

    public function test_a_comment_longer_than_one_thousand_characters_is_rejected(): void
    {
        $event = $this->endedEvent();
        $attendee = User::factory()->student()->create();
        $registration = $this->checkedInRegistration($event, $attendee);

        $this->actingAs($attendee);

        Livewire::test('feedback-form', ['registration' => $registration])
            ->set('rating', 4)
            ->set('comment', str_repeat('a', 1001))
            ->call('submit')
            ->assertHasErrors(['comment']);

        $this->assertDatabaseCount('event_feedback', 0);
    }

    public function test_feedback_is_not_available_before_the_event_ends(): void
    {
        $event = Event::factory()->published()->create([
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addHour(),
            'registration_deadline' => now()->subDay(),
        ]);
        $attendee = User::factory()->student()->create();
        $registration = $this->checkedInRegistration($event, $attendee);

        $this->actingAs($attendee);

        $this->assertComponentForbidden($registration);
    }

    public function test_attendees_who_did_not_check_in_cannot_leave_feedback(): void
    {
        $event = $this->endedEvent();
        $attendee = User::factory()->student()->create();
        $registration = Registration::factory()->create([
            'event_id' => $event->id,
            'user_id' => $attendee->id,
        ]);

        $this->actingAs($attendee);

        $this->assertComponentForbidden($registration);
    }

    public function test_attendees_cannot_leave_feedback_for_someone_else(): void
    {
        $event = $this->endedEvent();
        $registration = $this->checkedInRegistration($event);

        $this->actingAs(User::factory()->student()->create());

        $this->assertComponentForbidden($registration);
    }

    public function test_an_attendee_can_only_submit_feedback_once(): void
    {
        $event = $this->endedEvent();
        $attendee = User::factory()->student()->create();
        $registration = $this->checkedInRegistration($event, $attendee);

        EventFeedback::factory()->create([
            'registration_id' => $registration->id,
            'rating' => 3,
        ]);

        $this->actingAs($attendee);

        Livewire::test('feedback-form', ['registration' => $registration])
            ->assertSet('submitted', true)
            ->set('rating', 5)
            ->call('submit')
            ->assertSet('submitted', true);

        $this->assertDatabaseCount('event_feedback', 1);
        $this->assertSame(3, $registration->feedback()->firstOrFail()->rating);
    }

    public function test_my_registrations_page_shows_the_feedback_form_after_the_event_ends(): void
    {
        $event = $this->endedEvent();
        $attendee = User::factory()->student()->create();
        $this->checkedInRegistration($event, $attendee);

        $this->actingAs($attendee)
            ->get(route('registrations.index'))
            ->assertOk()
            ->assertSee(__('How was this event?'))
            ->assertSee(__('Submit feedback'));
    }

    public function test_my_registrations_page_hides_the_form_until_the_event_ends(): void
    {
        $event = Event::factory()->published()->create([
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addHour(),
            'registration_deadline' => now()->subDay(),
        ]);
        $attendee = User::factory()->student()->create();
        $this->checkedInRegistration($event, $attendee);

        $this->actingAs($attendee)
            ->get(route('registrations.index'))
            ->assertOk()
            ->assertDontSee(__('How was this event?'));
    }

    public function test_the_event_page_shows_the_feedback_form_to_checked_in_attendees(): void
    {
        $event = $this->endedEvent();
        $attendee = User::factory()->student()->create();
        $this->checkedInRegistration($event, $attendee);

        $this->actingAs($attendee)
            ->get(route('events.show', $event))
            ->assertOk()
            ->assertSee(__('How was this event?'));
    }

    public function test_the_event_page_hides_the_feedback_form_from_attendees_who_did_not_check_in(): void
    {
        $event = $this->endedEvent();
        $attendee = User::factory()->student()->create();
        Registration::factory()->create([
            'event_id' => $event->id,
            'user_id' => $attendee->id,
        ]);

        $this->actingAs($attendee)
            ->get(route('events.show', $event))
            ->assertOk()
            ->assertDontSee(__('How was this event?'));
    }

    public function test_submitted_feedback_replaces_the_form_with_a_thank_you(): void
    {
        $event = $this->endedEvent();
        $attendee = User::factory()->student()->create();
        $registration = $this->checkedInRegistration($event, $attendee);

        EventFeedback::factory()->create([
            'registration_id' => $registration->id,
            'rating' => 4,
        ]);

        $this->actingAs($attendee)
            ->get(route('registrations.index'))
            ->assertOk()
            ->assertSee(__('Thanks for your feedback!'))
            ->assertSee(__('You rated this event :rating out of 5.', ['rating' => 4]))
            ->assertDontSee(__('How was this event?'));
    }

    public function test_organizers_see_the_aggregate_feedback_on_the_insights_page(): void
    {
        $event = $this->endedEvent();

        $first = $this->checkedInRegistration($event);
        EventFeedback::factory()->create([
            'registration_id' => $first->id,
            'rating' => 5,
            'comment' => 'Excellent lineup of speakers.',
        ]);

        $second = $this->checkedInRegistration($event);
        EventFeedback::factory()->create([
            'registration_id' => $second->id,
            'rating' => 3,
            'comment' => 'The venue was a little crowded.',
        ]);

        // A checked-in attendee who has not rated the event yet.
        $this->checkedInRegistration($event);

        // Feedback from another event must not leak into these totals.
        $otherEvent = $this->endedEvent();
        EventFeedback::factory()->create([
            'registration_id' => $this->checkedInRegistration($otherEvent)->id,
            'rating' => 1,
            'comment' => 'Wrong event comment.',
        ]);

        $this->actingAs($event->organizer)
            ->get(route('events.insights', $event))
            ->assertOk()
            ->assertSee(__('Attendee feedback'))
            ->assertSee('4.0')
            ->assertSee('2 responses')
            ->assertSee('67% of attendees')
            ->assertSee('Excellent lineup of speakers.')
            ->assertSee('The venue was a little crowded.')
            ->assertDontSee('Wrong event comment.');
    }

    public function test_the_insights_page_does_not_reveal_who_left_the_feedback(): void
    {
        $event = $this->endedEvent();
        $attendee = User::factory()->student()->create(['name' => 'Maria Santos']);
        $registration = $this->checkedInRegistration($event, $attendee);

        EventFeedback::factory()->create([
            'registration_id' => $registration->id,
            'rating' => 5,
            'comment' => 'Loved the workshop.',
        ]);

        $this->actingAs($event->organizer)
            ->get(route('events.insights', $event))
            ->assertOk()
            ->assertSee('Loved the workshop.')
            ->assertDontSee('Maria Santos');
    }

    public function test_the_insights_page_shows_an_empty_state_without_feedback(): void
    {
        $event = $this->endedEvent();
        $this->checkedInRegistration($event);

        $this->actingAs($event->organizer)
            ->get(route('events.insights', $event))
            ->assertOk()
            ->assertSee(__('No feedback yet. Checked-in attendees can rate the event once it has ended.'));
    }

    public function test_admins_can_review_feedback_for_any_event(): void
    {
        $event = $this->endedEvent();
        EventFeedback::factory()->create([
            'registration_id' => $this->checkedInRegistration($event)->id,
            'rating' => 2,
            'comment' => 'Started late.',
        ]);

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('events.insights', $event))
            ->assertOk()
            ->assertSee('Started late.');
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

    private function assertComponentForbidden(Registration $registration): void
    {
        Livewire::test('feedback-form', ['registration' => $registration])
            ->assertStatus(403);
    }
}
