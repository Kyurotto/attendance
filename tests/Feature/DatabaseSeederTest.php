<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\Department;
use App\Models\Event;
use App\Models\EventFeedback;
use App\Models\Registration;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DatabaseSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_demo_dataset_is_seeded_without_duplicates(): void
    {
        $this->seed();
        $this->seed();

        $this->assertDatabaseCount('departments', 3);
        $this->assertDatabaseCount('academic_years', 2);
        $this->assertTrue(AcademicYear::query()->where('is_active', true)->exists());
        $this->assertSame(5, Student::query()->count());
        $this->assertSame(5, Event::query()->count());
        $this->assertSame(15, Registration::query()->count());
        $this->assertSame(7, Registration::query()->checkedIn()->count());
        $this->assertSame(1, Registration::query()->pending()->count());
        $this->assertSame(3, EventFeedback::query()->count());
        $this->assertDatabaseCount('notifications', 4);
        $this->assertSame('formal', Event::query()->where('slug', 'sports-fest-2025')->firstOrFail()->certificateTemplate()->value);

        $this->assertDatabaseHas('users', ['email' => 'admin@example.com', 'role' => 'admin']);
        $this->assertDatabaseHas('users', ['email' => 'organizer@example.com', 'role' => 'organizer']);
        $this->assertDatabaseHas('users', ['email' => 'officer@example.com', 'role' => 'officer']);

        foreach (['CCS', 'CBA', 'COE'] as $code) {
            $this->assertTrue(Department::query()->where('code', $code)->exists());
        }

        $published = Event::query()->where('status', 'published')->firstOrFail();

        $this->assertTrue($published->officers()->exists());
        $this->assertSame(User::query()->where('email', 'admin@example.com')->value('id'), $published->approved_by);
    }
}
