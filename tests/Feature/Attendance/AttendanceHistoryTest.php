<?php

namespace Tests\Feature\Attendance;

use App\Enums\RegistrationStatus;
use App\Models\Event;
use App\Models\Registration;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

class AttendanceHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_my_attendance_page_shows_summary_and_filters_by_date(): void
    {
        $student = Student::factory()->create();
        $user = $student->user;

        $inRange = Registration::factory()->checkedIn()->create([
            'user_id' => $user->id,
            'event_id' => Event::factory()->published()->create(['title' => 'In Range Event'])->id,
            'registered_at' => Carbon::parse('2026-05-10 09:00:00'),
        ]);
        $outRange = Registration::factory()->create([
            'user_id' => $user->id,
            'event_id' => Event::factory()->published()->create(['title' => 'Out Range Event'])->id,
            'registered_at' => Carbon::parse('2026-04-01 09:00:00'),
        ]);

        $this->actingAs($user);

        Livewire::test('pages::attendance.index')
            ->assertSee('Total records')
            ->assertSee('In Range Event')
            ->assertSee('Out Range Event')
            ->set('dateFrom', '2026-05-01')
            ->set('dateTo', '2026-05-31')
            ->assertSee('In Range Event')
            ->assertDontSee('Out Range Event')
            ->assertSet('summary.total', 1)
            ->assertSet('summary.timed_in', 1)
            ->assertSet('summary.timed_out', 0);

        $this->assertNotNull($inRange->id);
        $this->assertNotNull($outRange->id);
    }

    public function test_student_my_attendance_export_respects_date_filter(): void
    {
        $student = Student::factory()->create();
        $user = $student->user;

        Registration::factory()->checkedIn()->create([
            'user_id' => $user->id,
            'event_id' => Event::factory()->published()->create(['title' => 'May Event'])->id,
            'registered_at' => Carbon::parse('2026-05-10 09:00:00'),
        ]);
        Registration::factory()->create([
            'user_id' => $user->id,
            'event_id' => Event::factory()->published()->create(['title' => 'April Event'])->id,
            'registered_at' => Carbon::parse('2026-04-01 09:00:00'),
        ]);

        $response = $this->actingAs($user)->get(route('attendance.export', [
            'from' => '2026-05-01',
            'to' => '2026-05-31',
        ]));

        $response->assertOk();
        $content = $response->streamedContent();

        $this->assertStringContainsString('May Event', $content);
        $this->assertStringNotContainsString('April Event', $content);
    }

    public function test_admin_student_attendance_history_filters_and_exports(): void
    {
        $admin = User::factory()->admin()->create();
        $student = Student::factory()->create();

        Registration::factory()->checkedIn()->create([
            'user_id' => $student->user_id,
            'event_id' => Event::factory()->published()->create(['title' => 'Leadership Summit'])->id,
            'registered_at' => Carbon::parse('2026-05-10 09:00:00'),
        ]);
        Registration::factory()->create([
            'user_id' => $student->user_id,
            'event_id' => Event::factory()->published()->create(['title' => 'Sports Fest'])->id,
            'registered_at' => Carbon::parse('2026-04-01 09:00:00'),
        ]);

        $this->actingAs($admin);

        Livewire::test('pages::admin.student-attendance', ['student' => $student])
            ->assertSee('Leadership Summit')
            ->assertSee('Sports Fest')
            ->set('search', 'Leadership')
            ->assertSee('Leadership Summit')
            ->assertDontSee('Sports Fest')
            ->set('search', '')
            ->set('dateFrom', '2026-05-01')
            ->set('dateTo', '2026-05-31')
            ->assertSee('Leadership Summit')
            ->assertDontSee('Sports Fest');

        $response = $this->get(route('admin.students.attendance.export', [
            'student' => $student,
            'q' => 'Leadership',
            'from' => '2026-05-01',
            'to' => '2026-05-31',
        ]));

        $response->assertOk();
        $content = $response->streamedContent();
        $this->assertStringContainsString('Leadership Summit', $content);
        $this->assertStringNotContainsString('Sports Fest', $content);
    }

    public function test_my_attendance_filters_by_search_and_attendance_state_and_export_follows(): void
    {
        $student = Student::factory()->create();
        $user = $student->user;

        Registration::factory()->checkedIn()->create([
            'user_id' => $user->id,
            'event_id' => Event::factory()->published()->create(['title' => 'Alpha Summit'])->id,
            'checked_out_at' => null,
            'registered_at' => Carbon::parse('2026-05-10 09:00:00'),
        ]);
        Registration::factory()->checkedIn()->create([
            'user_id' => $user->id,
            'event_id' => Event::factory()->published()->create(['title' => 'Bravo Summit'])->id,
            'checked_out_at' => Carbon::parse('2026-05-10 12:00:00'),
            'registered_at' => Carbon::parse('2026-05-10 08:00:00'),
        ]);
        Registration::factory()->create([
            'user_id' => $user->id,
            'event_id' => Event::factory()->published()->create(['title' => 'Charlie Summit'])->id,
            'status' => RegistrationStatus::Registered,
            'registered_at' => Carbon::parse('2026-05-10 07:00:00'),
        ]);

        $this->actingAs($user);

        Livewire::test('pages::attendance.index')
            ->set('search', 'Alpha')
            ->assertSee('Alpha Summit')
            ->assertDontSee('Bravo Summit')
            ->assertDontSee('Charlie Summit')
            ->set('search', '')
            ->set('attendanceState', 'timed_out')
            ->assertSee('Bravo Summit')
            ->assertDontSee('Alpha Summit')
            ->assertDontSee('Charlie Summit')
            ->assertSet('summary.total', 1)
            ->assertSet('summary.timed_in', 1)
            ->assertSet('summary.timed_out', 1);

        $content = $this->get(route('attendance.export', [
            'attendance' => 'timed_out',
            'q' => 'Bravo',
        ]))->streamedContent();

        $this->assertStringContainsString('Bravo Summit', $content);
        $this->assertStringNotContainsString('Alpha Summit', $content);
        $this->assertStringNotContainsString('Charlie Summit', $content);
    }

    public function test_admin_student_history_attendance_state_filter_and_export_follow(): void
    {
        $admin = User::factory()->admin()->create();
        $student = Student::factory()->create();

        Registration::factory()->checkedIn()->create([
            'user_id' => $student->user_id,
            'event_id' => Event::factory()->published()->create(['title' => 'Still In Event'])->id,
            'checked_out_at' => null,
            'registered_at' => Carbon::parse('2026-05-10 09:00:00'),
        ]);
        Registration::factory()->checkedIn()->create([
            'user_id' => $student->user_id,
            'event_id' => Event::factory()->published()->create(['title' => 'Done Event'])->id,
            'checked_out_at' => Carbon::parse('2026-05-10 12:00:00'),
            'registered_at' => Carbon::parse('2026-05-10 08:00:00'),
        ]);

        $this->actingAs($admin);

        Livewire::test('pages::admin.student-attendance', ['student' => $student])
            ->set('attendanceState', 'timed_in')
            ->assertSee('Still In Event')
            ->assertDontSee('Done Event')
            ->assertSet('summary.total', 1)
            ->assertSet('summary.timed_in', 1)
            ->assertSet('summary.timed_out', 0);

        $content = $this->get(route('admin.students.attendance.export', [
            'student' => $student,
            'attendance' => 'timed_in',
        ]))->streamedContent();

        $this->assertStringContainsString('Still In Event', $content);
        $this->assertStringNotContainsString('Done Event', $content);
    }

    public function test_bulk_time_out_button_shows_count_and_marks_checked_in_attendees(): void
    {
        $event = Event::factory()->published()->create([
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addHour(),
            'registration_deadline' => now()->subMinutes(30),
        ]);
        $officer = User::factory()->officer()->create();
        $event->officers()->attach($officer);

        $checkedIn = Registration::factory()->checkedIn()->create([
            'event_id' => $event->id,
            'checked_out_at' => null,
        ]);
        $timedOut = Registration::factory()->checkedIn()->create([
            'event_id' => $event->id,
            'checked_out_at' => now(),
        ]);
        $notTimedIn = Registration::factory()->create([
            'event_id' => $event->id,
            'status' => RegistrationStatus::Registered,
        ]);

        $this->actingAs($officer);

        Livewire::test('pages::events.attendees', ['event' => $event])
            ->assertSee('Time out all (1)')
            ->call('markAllTimedOut')
            ->assertDontSee('Time out all (');

        $this->assertNotNull($checkedIn->refresh()->checked_out_at);
        $this->assertNotNull($timedOut->refresh()->checked_out_at);
        $this->assertNull($notTimedIn->refresh()->checked_out_at);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'registration.checked_out.bulk',
            'auditable_id' => $event->id,
        ]);
    }

    public function test_event_attendance_export_respects_filters(): void
    {
        $admin = User::factory()->admin()->create();
        $event = Event::factory()->published()->create();

        $timedInUser = User::factory()->create(['name' => 'Alpha Person']);
        Student::factory()->for($timedInUser)->create(['student_no' => 'A-001']);
        Registration::factory()->checkedIn()->create([
            'event_id' => $event->id,
            'user_id' => $timedInUser->id,
            'checked_out_at' => null,
        ]);

        $timedOutUser = User::factory()->create(['name' => 'Bravo Person']);
        Student::factory()->for($timedOutUser)->create(['student_no' => 'B-002']);
        Registration::factory()->checkedIn()->create([
            'event_id' => $event->id,
            'user_id' => $timedOutUser->id,
            'checked_out_at' => now(),
        ]);

        $this->actingAs($admin);

        $content = $this->get(route('events.attendance.report', [
            'event' => $event,
            'q' => 'Alpha',
            'attendance' => 'timed_in',
        ]))->streamedContent();

        $this->assertStringContainsString('Alpha Person', $content);
        $this->assertStringNotContainsString('Bravo Person', $content);

        $this->get(route('events.attendance.report', [
            'event' => $event,
            'q' => 'Alpha',
            'attendance' => 'timed_in',
            'format' => 'pdf',
        ]))->assertOk();
    }

    public function test_attendees_page_shows_history_link_for_admin_and_clears_filters(): void
    {
        $admin = User::factory()->admin()->create();
        $event = Event::factory()->published()->create([
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addHour(),
            'registration_deadline' => now()->subMinutes(30),
        ]);
        $event->officers()->attach($admin); // not needed for admin but harmless

        $student = Student::factory()->create();
        Registration::factory()->checkedIn()->create([
            'event_id' => $event->id,
            'user_id' => $student->user_id,
            'checked_out_at' => null,
        ]);

        $this->actingAs($admin);

        Livewire::test('pages::events.attendees', ['event' => $event])
            ->assertSee('History')
            ->set('search', 'something')
            ->assertSee('Clear filters')
            ->call('clearFilters')
            ->assertSet('search', '')
            ->assertSet('statusFilter', '')
            ->assertSet('attendanceFilter', '')
            ->assertDontSee('Clear filters');
    }
}
