<?php

namespace Tests\Feature\Events;

use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

class CalendarTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_from_the_calendar(): void
    {
        $this->get(route('events.calendar'))->assertRedirect(route('login'));
        $this->get(route('registrations.calendar'))->assertRedirect(route('login'));
        $this->get(route('events.calendar.feed'))->assertRedirect(route('login'));
    }

    public function test_the_calendar_lists_published_events_in_the_selected_month(): void
    {
        $user = User::factory()->student()->create();

        Event::factory()->published()->create([
            'title' => 'Robotics Expo',
            'starts_at' => now()->startOfMonth()->addDays(4)->setTime(10, 0),
            'ends_at' => now()->startOfMonth()->addDays(4)->setTime(12, 0),
        ]);

        Event::factory()->create([
            'title' => 'Secret Planning',
            'starts_at' => now()->startOfMonth()->addDays(6)->setTime(10, 0),
        ]);

        $this->actingAs($user)
            ->get(route('events.calendar'))
            ->assertOk()
            ->assertSee('Robotics Expo')
            ->assertSee(now()->format('F Y'))
            ->assertDontSee('Secret Planning');
    }

    public function test_the_calendar_moves_between_months(): void
    {
        $user = User::factory()->student()->create();
        $nextMonth = now()->addMonthNoOverflow()->startOfMonth()->addDays(3)->setTime(9, 0);

        Event::factory()->published()->create([
            'title' => 'Next Month Meetup',
            'starts_at' => $nextMonth,
            'ends_at' => $nextMonth->copy()->addHours(2),
        ]);

        $this->actingAs($user);

        Livewire::test('pages::events.calendar')
            ->assertSet('month', now()->format('Y-m'))
            ->assertDontSee('Next Month Meetup')
            ->call('nextMonth')
            ->assertSet('month', now()->addMonthNoOverflow()->format('Y-m'))
            ->assertSee('Next Month Meetup')
            ->call('previousMonth')
            ->assertSet('month', now()->format('Y-m'))
            ->assertDontSee('Next Month Meetup')
            ->call('nextMonth')
            ->call('currentMonth')
            ->assertSet('month', now()->format('Y-m'));
    }

    public function test_an_invalid_month_falls_back_to_the_current_month(): void
    {
        $this->actingAs(User::factory()->student()->create());

        Livewire::test('pages::events.calendar')
            ->set('month', 'not-a-month')
            ->assertSet('month', now()->format('Y-m'));
    }

    public function test_an_event_can_be_downloaded_as_an_ics_file(): void
    {
        $user = User::factory()->student()->create();

        $startsAt = Carbon::parse('2026-12-20 09:00:00');
        $endsAt = Carbon::parse('2026-12-20 11:30:00');

        $event = Event::factory()->published()->create([
            'title' => 'Science Fair; Finals',
            'venue' => 'Gym, Main Campus',
            'description' => "Line one\nLine two",
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
        ]);

        $response = $this->actingAs($user)->get(route('events.calendar.event', $event));

        $response->assertOk();

        $this->assertStringContainsString('text/calendar', (string) $response->headers->get('content-type'));
        $this->assertStringContainsString('.ics', (string) $response->headers->get('content-disposition'));

        $ics = $response->streamedContent();
        $unfolded = str_replace("\r\n ", '', $ics);

        $this->assertStringContainsString("BEGIN:VCALENDAR\r\n", $ics);
        $this->assertStringContainsString("VERSION:2.0\r\n", $ics);
        $this->assertStringContainsString('BEGIN:VEVENT', $ics);
        $this->assertStringContainsString('DTSTART:'.$startsAt->copy()->utc()->format('Ymd\THis\Z'), $ics);
        $this->assertStringContainsString('DTEND:'.$endsAt->copy()->utc()->format('Ymd\THis\Z'), $ics);
        $this->assertStringContainsString('SUMMARY:Science Fair\; Finals', $unfolded);
        $this->assertStringContainsString('LOCATION:Gym\, Main Campus', $unfolded);
        $this->assertStringContainsString('DESCRIPTION:Line one\nLine two', $unfolded);
        $this->assertStringContainsString("END:VCALENDAR\r\n", $ics);
    }

    public function test_the_generated_calendar_folds_every_line_to_seventy_five_octets(): void
    {
        $event = Event::factory()->published()->create([
            'title' => str_repeat('Very long event title ', 6),
            'description' => str_repeat('Description with accents é and commas, semicolons; ', 8),
        ]);

        $ics = $this->actingAs(User::factory()->student()->create())
            ->get(route('events.calendar.event', $event))
            ->streamedContent();

        foreach (explode("\r\n", rtrim($ics, "\r\n")) as $line) {
            $this->assertLessThanOrEqual(75, strlen($line), "Line exceeds 75 octets: {$line}");
        }
    }

    public function test_draft_events_are_not_downloadable_by_students(): void
    {
        $draft = Event::factory()->create(['title' => 'Draft Event']);

        $this->actingAs(User::factory()->student()->create())
            ->get(route('events.calendar.event', $draft))
            ->assertNotFound();

        $this->actingAs($draft->organizer)
            ->get(route('events.calendar.event', $draft))
            ->assertOk();
    }

    public function test_the_registration_feed_contains_only_the_users_active_events(): void
    {
        $user = User::factory()->student()->create();

        $mine = Event::factory()->published()->create([
            'title' => 'My Event',
            'starts_at' => now()->addDays(3),
            'ends_at' => now()->addDays(3)->addHours(2),
        ]);
        $other = Event::factory()->published()->create(['title' => 'Other Event']);
        $cancelled = Event::factory()->published()->create(['title' => 'Cancelled Event']);

        Registration::factory()->create(['user_id' => $user->id, 'event_id' => $mine->id]);
        Registration::factory()->create(['event_id' => $other->id]);
        Registration::factory()->cancelled()->create(['user_id' => $user->id, 'event_id' => $cancelled->id]);

        $ics = $this->actingAs($user)
            ->get(route('registrations.calendar'))
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString('My Event', $ics);
        $this->assertStringNotContainsString('Other Event', $ics);
        $this->assertStringNotContainsString('Cancelled Event', $ics);
    }

    public function test_the_upcoming_feed_lists_only_published_events_that_have_not_ended(): void
    {
        Event::factory()->published()->create(['title' => 'Upcoming Assembly']);

        Event::factory()->published()->create([
            'title' => 'Past Assembly',
            'starts_at' => now()->subWeek(),
            'ends_at' => now()->subWeek()->addHours(2),
        ]);

        Event::factory()->create([
            'title' => 'Draft Assembly',
            'starts_at' => now()->addWeek(),
            'ends_at' => now()->addWeek()->addHours(2),
        ]);

        $ics = $this->actingAs(User::factory()->student()->create())
            ->get(route('events.calendar.feed'))
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString('Upcoming Assembly', $ics);
        $this->assertStringNotContainsString('Past Assembly', $ics);
        $this->assertStringNotContainsString('Draft Assembly', $ics);
    }

    public function test_an_event_without_an_end_time_still_produces_a_valid_range(): void
    {
        $startsAt = Carbon::parse('2026-12-20 09:00:00');

        $event = Event::factory()->published()->create([
            'starts_at' => $startsAt,
            'ends_at' => null,
        ]);

        $ics = $this->actingAs(User::factory()->student()->create())
            ->get(route('events.calendar.event', $event))
            ->streamedContent();

        $this->assertStringContainsString('DTSTART:'.$startsAt->copy()->utc()->format('Ymd\THis\Z'), $ics);
        $this->assertStringContainsString('DTEND:'.$startsAt->copy()->addHour()->utc()->format('Ymd\THis\Z'), $ics);
    }
}
