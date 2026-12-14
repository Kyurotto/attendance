<?php

namespace Tests\Feature\Events;

use App\Enums\RegistrationStatus;
use App\Models\AcademicYear;
use App\Models\Event;
use App\Models\Registration;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AcademicYearAttendanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_attendance_links_to_student_academic_year(): void
    {
        $academicYear = AcademicYear::factory()->create(['name' => '2024-2025', 'semester' => '1st']);

        $studentUser = User::factory()->student()->create();
        Student::factory()->forUser($studentUser)->create([
            'academic_year_id' => $academicYear->id,
        ]);

        $organizer = User::factory()->organizer()->create();
        $event = Event::factory()->published()->create([
            'organizer_id' => $organizer->id,
            'academic_year_id' => $academicYear->id,
            // Starts soon: registration is still open and the check-in window
            // (one hour before the start) has already opened.
            'starts_at' => now()->addMinutes(30),
            'ends_at' => now()->addHours(2),
        ]);

        $this->actingAs($studentUser);
        Livewire::test('pages::events.show', ['event' => $event])->call('register');

        $registration = Registration::query()->where('event_id', $event->id)->firstOrFail();

        $officer = User::factory()->officer()->create();
        $event->officers()->attach($officer);

        $this->actingAs($officer);
        Livewire::test('pages::events.attendees', ['event' => $event])
            ->call('checkInByToken', $registration->qrUrl())
            ->assertSet('scanVariant', 'success');

        $registration->refresh();

        $this->assertSame(RegistrationStatus::CheckedIn, $registration->status);
        $this->assertSame($academicYear->id, $registration->event->academic_year_id);
        $this->assertSame($academicYear->id, $registration->user->student->academic_year_id);
        $this->assertSame($academicYear->id, $event->academicYear->id);
    }

    public function test_organizers_pick_the_academic_year_when_posting_an_event(): void
    {
        $academicYear = AcademicYear::factory()->create(['name' => '2025-2026', 'semester' => '2nd']);
        $organizer = User::factory()->organizer()->create();

        $this->actingAs($organizer);

        Livewire::test('pages::events.form')
            ->set('title', 'Science Fair')
            ->set('venue', 'Main Gym')
            ->set('starts_at', now()->addDays(3)->format('Y-m-d\TH:i'))
            ->set('ends_at', now()->addDays(3)->addHours(3)->format('Y-m-d\TH:i'))
            ->set('academic_year_id', $academicYear->id)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('events', [
            'title' => 'Science Fair',
            'organizer_id' => $organizer->id,
            'academic_year_id' => $academicYear->id,
        ]);
    }

    public function test_analytics_export_filters_events_by_academic_year(): void
    {
        $yearA = AcademicYear::factory()->create(['name' => '2023-2024']);
        $yearB = AcademicYear::factory()->create(['name' => '2024-2025']);

        Event::factory()->published()->create([
            'title' => 'Year A Summit',
            'academic_year_id' => $yearA->id,
            'starts_at' => now()->subDays(2),
            'ends_at' => now()->subDays(2)->addHours(2),
        ]);
        Event::factory()->published()->create([
            'title' => 'Year B Summit',
            'academic_year_id' => $yearB->id,
            'starts_at' => now()->subDays(2),
            'ends_at' => now()->subDays(2)->addHours(2),
        ]);

        $admin = User::factory()->admin()->create();

        $csv = $this->actingAs($admin)
            ->get(route('admin.analytics.export', ['academic_year' => $yearA->id]))
            ->streamedContent();

        $this->assertStringContainsString('Year A Summit', $csv);
        $this->assertStringContainsString('2023-2024', $csv);
        $this->assertStringNotContainsString('Year B Summit', $csv);
    }

    public function test_events_can_be_created_without_an_academic_year(): void
    {
        $organizer = User::factory()->organizer()->create();

        $this->actingAs($organizer);

        Livewire::test('pages::events.form')
            ->set('title', 'General Assembly')
            ->set('venue', 'Quadrangle')
            ->set('starts_at', now()->addDays(5)->format('Y-m-d\TH:i'))
            ->set('academic_year_id', null)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('events', [
            'title' => 'General Assembly',
            'academic_year_id' => null,
        ]);
    }
}
