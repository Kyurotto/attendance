<?php

namespace Tests\Feature\Admin;

use App\Enums\RegistrationStatus;
use App\Models\Department;
use App\Models\Event;
use App\Models\EventFeedback;
use App\Models\Registration;
use App\Models\Student;
use App\Models\User;
use App\Support\AnalyticsReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AnalyticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_admins_cannot_view_the_analytics_page(): void
    {
        foreach ([User::factory()->organizer()->create(), User::factory()->officer()->create(), User::factory()->student()->create()] as $user) {
            $this->actingAs($user)
                ->get(route('admin.analytics.index'))
                ->assertForbidden();
        }
    }

    public function test_admins_can_view_the_analytics_page(): void
    {
        $admin = User::factory()->admin()->create();
        $event = $this->finishedEvent(['title' => 'Leadership Summit']);
        Registration::factory()->checkedIn()->create(['event_id' => $event->id]);

        $this->actingAs($admin)
            ->get(route('admin.analytics.index'))
            ->assertOk()
            ->assertSee('Analytics')
            ->assertSee('Leadership Summit');
    }

    public function test_totals_only_include_finished_published_events(): void
    {
        $finished = $this->finishedEvent();
        Registration::factory()->checkedIn()->count(2)->create(['event_id' => $finished->id]);
        Registration::factory()->create(['event_id' => $finished->id]);
        Registration::factory()->waitlisted()->create(['event_id' => $finished->id]);
        Registration::factory()->cancelled()->create(['event_id' => $finished->id]);

        $upcoming = Event::factory()->published()->create([
            'starts_at' => now()->addWeek(),
            'ends_at' => now()->addWeek()->addHours(2),
        ]);
        Registration::factory()->create(['event_id' => $upcoming->id]);

        $draft = Event::factory()->create([
            'starts_at' => now()->subWeek(),
            'ends_at' => now()->subWeek()->addHours(2),
        ]);
        Registration::factory()->create(['event_id' => $draft->id]);

        $summary = AnalyticsReport::forPeriod('all')->summary();

        $this->assertSame(1, $summary['totals']['events']);
        $this->assertSame(3, $summary['totals']['registered']);
        $this->assertSame(2, $summary['totals']['checked_in']);
        $this->assertSame(67, $summary['totals']['attendance_rate']);
        $this->assertSame(1, $summary['totals']['waitlisted']);
        $this->assertSame(1, $summary['totals']['cancelled']);

        $this->assertCount(1, $summary['events']);
        $this->assertSame($finished->id, $summary['events'][0]['id']);
        $this->assertSame(67, $summary['events'][0]['attendance_rate']);
        $this->assertSame(2, $summary['events'][0]['checked_in']);
    }

    public function test_events_are_listed_newest_first_and_carry_their_fill_rate(): void
    {
        $older = $this->finishedEvent([
            'title' => 'Older Event',
            'starts_at' => now()->subWeeks(4),
            'ends_at' => now()->subWeeks(4)->addHours(2),
            'max_participants' => 10,
        ]);
        $newer = $this->finishedEvent([
            'title' => 'Newer Event',
            'starts_at' => now()->subWeek(),
            'ends_at' => now()->subWeek()->addHours(2),
            'max_participants' => 4,
        ]);

        Registration::factory()->count(3)->create(['event_id' => $older->id]);
        Registration::factory()->checkedIn()->count(2)->create(['event_id' => $newer->id]);

        $events = AnalyticsReport::forPeriod('all')->events();

        $this->assertSame([$newer->id, $older->id], array_column($events, 'id'));
        $this->assertSame(50, $events[0]['fill_rate']);
        $this->assertSame(30, $events[1]['fill_rate']);
        $this->assertNull($events[1]['feedback_average']);
    }

    public function test_the_period_filter_excludes_older_events(): void
    {
        $old = $this->finishedEvent([
            'starts_at' => now()->subDays(200),
            'ends_at' => now()->subDays(200)->addHours(2),
        ]);
        $recent = $this->finishedEvent([
            'starts_at' => now()->subDays(5),
            'ends_at' => now()->subDays(5)->addHours(2),
        ]);

        Registration::factory()->create(['event_id' => $old->id]);
        Registration::factory()->create(['event_id' => $recent->id]);

        $this->assertSame([$recent->id], array_column(AnalyticsReport::forPeriod('30')->events(), 'id'));
        $this->assertCount(2, AnalyticsReport::forPeriod('365')->events());
        $this->assertCount(2, AnalyticsReport::forPeriod('all')->events());
        $this->assertSame(
            array_column(AnalyticsReport::forPeriod('all')->events(), 'id'),
            array_column(AnalyticsReport::forPeriod('bogus')->events(), 'id'),
        );
    }

    public function test_the_department_breakdown_reports_check_in_rates(): void
    {
        $ccs = Department::factory()->create(['code' => 'CCS', 'name' => 'College of Computer Studies']);
        $cba = Department::factory()->create(['code' => 'CBA', 'name' => 'College of Business Administration']);
        $event = $this->finishedEvent();

        foreach ([$ccs, $ccs, $cba] as $index => $department) {
            $user = User::factory()->student()->create();
            Student::factory()->forUser($user)->create(['department_id' => $department->id]);

            $registration = Registration::factory()->create([
                'event_id' => $event->id,
                'user_id' => $user->id,
            ]);

            if ($index !== 1) {
                $registration->forceFill([
                    'status' => RegistrationStatus::CheckedIn,
                    'checked_in_at' => now(),
                ])->save();
            }
        }

        $departments = AnalyticsReport::forPeriod('all')->summary()['departments'];

        $this->assertSame('CCS', $departments[0]['code']);
        $this->assertSame(2, $departments[0]['total']);
        $this->assertSame(1, $departments[0]['checked_in']);
        $this->assertSame(50, $departments[0]['rate']);

        $this->assertSame('CBA', $departments[1]['code']);
        $this->assertSame(1, $departments[1]['total']);
        $this->assertSame(1, $departments[1]['checked_in']);
        $this->assertSame(100, $departments[1]['rate']);
    }

    public function test_the_average_rating_is_weighted_by_responses(): void
    {
        $first = $this->finishedEvent();
        $second = $this->finishedEvent([
            'starts_at' => now()->subWeeks(2),
            'ends_at' => now()->subWeeks(2)->addHours(2),
        ]);

        foreach ([5, 5] as $rating) {
            $registration = Registration::factory()->checkedIn()->create(['event_id' => $first->id]);
            EventFeedback::factory()->create(['registration_id' => $registration->id, 'rating' => $rating]);
        }

        $registration = Registration::factory()->checkedIn()->create(['event_id' => $second->id]);
        EventFeedback::factory()->create(['registration_id' => $registration->id, 'rating' => 3]);

        $totals = AnalyticsReport::forPeriod('all')->summary()['totals'];

        $this->assertSame(3, $totals['feedback_count']);
        $this->assertSame(4.3, $totals['feedback_average']);
    }

    public function test_admins_can_export_the_analytics_table_as_csv(): void
    {
        $admin = User::factory()->admin()->create();
        $event = $this->finishedEvent(['title' => 'Research Congress']);
        Registration::factory()->checkedIn()->create(['event_id' => $event->id]);

        $response = $this->actingAs($admin)->get(route('admin.analytics.export', ['period' => 'all']));

        $response->assertOk();

        $csv = $response->streamedContent();

        $this->assertStringContainsString('Event,Slug,Organizer', $csv);
        $this->assertStringContainsString('Research Congress', $csv);
        $this->assertStringContainsString('Attendance %', $csv);
    }

    public function test_non_admins_cannot_export_the_analytics_table(): void
    {
        $this->actingAs(User::factory()->organizer()->create())
            ->get(route('admin.analytics.export'))
            ->assertForbidden();
    }

    /**
     * Create an event that has already finished.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function finishedEvent(array $attributes = []): Event
    {
        return Event::factory()->published()->create(array_merge([
            'starts_at' => now()->subWeek(),
            'ends_at' => now()->subWeek()->addHours(3),
            'registration_deadline' => now()->subWeeks(2),
            'max_participants' => 100,
        ], $attributes));
    }
}
