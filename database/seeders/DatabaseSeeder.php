<?php

namespace Database\Seeders;

use App\Enums\CertificateTemplate;
use App\Enums\EventRegistrationMode;
use App\Enums\EventStatus;
use App\Enums\RegistrationStatus;
use App\Enums\UserRole;
use App\Models\Department;
use App\Models\Event;
use App\Models\EventFeedback;
use App\Models\EventSession;
use App\Models\Registration;
use App\Models\SessionAttendance;
use App\Models\Student;
use App\Models\User;
use App\Notifications\RegistrationConfirmed;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call(AcademicStructureSeeder::class);

        $admin = $this->user('System Administrator', 'admin@example.com', UserRole::Admin);
        $organizer = $this->user('Event Organizer', 'organizer@example.com', UserRole::Organizer);
        $officer = $this->user('Attendance Officer', 'officer@example.com', UserRole::Officer);

        $students = [];

        $departments = [
            ['code' => 'CCS', 'name' => 'College of Computer Studies', 'programs' => ['BSIT', 'BSCS']],
            ['code' => 'CBA', 'name' => 'College of Business Administration', 'programs' => ['BSBA']],
            ['code' => 'COE', 'name' => 'College of Engineering', 'programs' => ['BSCE', 'BSME']],
        ];

        foreach ($departments as $index => $department) {
            $record = Department::query()->updateOrCreate(
                ['code' => $department['code']],
                ['name' => $department['name']],
            );

            foreach ($department['programs'] as $programIndex => $program) {
                $number = $index + 1;
                $studentNo = sprintf('2026-%05d', ($index * 10) + $programIndex + 1);

                $student = $this->user(
                    "Student {$number}-".($programIndex + 1),
                    Str::lower($program).'.student'.($index + 1).($programIndex + 1).'@example.com',
                    UserRole::Student,
                );

                Student::query()->updateOrCreate(
                    ['student_no' => $studentNo],
                    [
                        'user_id' => $student->id,
                        'department_id' => $record->id,
                        'program' => $program,
                        'year_level' => 2,
                    ],
                );

                $students[] = $student;
            }
        }

        $upcoming = Event::query()->updateOrCreate(
            ['slug' => 'general-orientation-2026'],
            [
                'organizer_id' => $organizer->id,
                'title' => 'General Orientation 2026',
                'description' => 'Welcome program for new students, including the attendance system briefing.',
                'venue' => 'University Gymnasium',
                'starts_at' => Carbon::now()->addWeeks(2)->setTime(8, 0),
                'ends_at' => Carbon::now()->addWeeks(2)->setTime(12, 0),
                'registration_deadline' => Carbon::now()->addWeek()->setTime(23, 59),
                'max_participants' => 500,
                'registration_mode' => EventRegistrationMode::Approval,
                'public_token' => str_repeat('orient26', 6),
                'status' => EventStatus::Published,
                'submitted_at' => Carbon::now()->subDays(3),
                'approved_by' => $admin->id,
                'approved_at' => Carbon::now()->subDays(2),
            ],
        );

        $upcoming->officers()->sync([$officer->id]);

        $pending = Event::query()->updateOrCreate(
            ['slug' => 'intramurals-opening-2026'],
            [
                'organizer_id' => $organizer->id,
                'title' => 'Intramurals Opening 2026',
                'description' => 'Parade of colleges followed by the opening ceremonies.',
                'venue' => 'Covered Court',
                'starts_at' => Carbon::now()->addWeeks(4)->setTime(13, 0),
                'ends_at' => Carbon::now()->addWeeks(4)->setTime(17, 0),
                'registration_deadline' => Carbon::now()->addWeeks(3),
                'max_participants' => 300,
                'status' => EventStatus::Pending,
                'submitted_at' => Carbon::now()->subHours(6),
            ],
        );

        $pending->officers()->sync([$officer->id]);

        Event::query()->updateOrCreate(
            ['slug' => 'research-congress-2026'],
            [
                'organizer_id' => $organizer->id,
                'title' => 'Research Congress 2026',
                'description' => 'Undergraduate research presentations from all departments.',
                'venue' => 'Main Auditorium',
                'starts_at' => Carbon::now()->addMonths(2)->setTime(8, 30),
                'ends_at' => Carbon::now()->addMonths(2)->setTime(16, 30),
                'registration_deadline' => Carbon::now()->addMonths(2)->subWeek(),
                'max_participants' => 150,
                'status' => EventStatus::Draft,
            ],
        );

        foreach (array_slice($students, 0, 4) as $index => $student) {
            $registration = Registration::query()->updateOrCreate(
                ['event_id' => $upcoming->id, 'user_id' => $student->id],
                [
                    'status' => RegistrationStatus::Registered,
                    'registered_at' => Carbon::now()->subDay(),
                ],
            );

            // Seed a few inbox entries so the notification center is not empty.
            $student->notifications()->updateOrCreate(
                ['id' => $this->notificationId($student)],
                [
                    'type' => RegistrationConfirmed::class,
                    'data' => (new RegistrationConfirmed($registration))->toArray($student),
                    'read_at' => $index === 0 ? null : Carbon::now()->subHours($index + 1),
                ],
            );
        }

        // A public signup waiting for approval so the review flow has data.
        Registration::query()->updateOrCreate(
            ['event_id' => $upcoming->id, 'user_id' => $students[4]->id],
            [
                'status' => RegistrationStatus::Pending,
                'registered_at' => Carbon::now()->subHours(3),
            ],
        );

        $live = Event::query()->updateOrCreate(
            ['slug' => 'welcome-assembly-2026'],
            [
                'organizer_id' => $organizer->id,
                'title' => 'Welcome Assembly 2026',
                'description' => 'Opening assembly for the second semester, with a live attendance demo.',
                'venue' => 'Main Auditorium',
                'starts_at' => Carbon::now()->subMinutes(30),
                'ends_at' => Carbon::now()->addHours(2),
                'registration_deadline' => Carbon::now()->subDay(),
                'max_participants' => 250,
                'status' => EventStatus::Published,
                'submitted_at' => Carbon::now()->subDays(2),
                'approved_by' => $admin->id,
                'approved_at' => Carbon::now()->subDay(),
            ],
        );

        $live->officers()->sync([$officer->id]);

        foreach ($students as $index => $student) {
            $checkedIn = $index < 3;

            Registration::query()->updateOrCreate(
                ['event_id' => $live->id, 'user_id' => $student->id],
                [
                    'status' => $checkedIn ? RegistrationStatus::CheckedIn : RegistrationStatus::Registered,
                    'registered_at' => Carbon::now()->subHours(2),
                    'checked_in_at' => $checkedIn ? Carbon::now()->subMinutes(15 + $index) : null,
                    'checked_in_by' => $checkedIn ? $officer->id : null,
                    'check_in_method' => $checkedIn ? 'manual' : null,
                ],
            );
        }

        $past = Event::query()->updateOrCreate(
            ['slug' => 'sports-fest-2025'],
            [
                'organizer_id' => $organizer->id,
                'title' => 'Sports Fest 2025',
                'description' => 'Inter-college sports tournament and closing ceremony.',
                'venue' => 'University Grounds',
                'starts_at' => Carbon::now()->subWeeks(3)->setTime(8, 0),
                'ends_at' => Carbon::now()->subWeeks(3)->setTime(17, 0),
                'registration_deadline' => Carbon::now()->subWeeks(3)->subDays(2)->setTime(23, 59),
                'max_participants' => 100,
                'status' => EventStatus::Published,
                'certificate_template' => CertificateTemplate::Formal->value,
                'certificate_issuer' => 'College of Computer Studies',
                'submitted_at' => Carbon::now()->subWeeks(4),
                'approved_by' => $admin->id,
                'approved_at' => Carbon::now()->subWeeks(4)->addDay(),
            ],
        );

        $past->officers()->sync([$officer->id]);

        $ratings = [5, 4, 5];
        $comments = [
            'Great opening ceremony and well-run brackets.',
            'Smooth check-in, though the afternoon games ran late.',
            'Loved the team spirit. More events like this, please.',
        ];

        foreach ($students as $index => $student) {
            $checkedIn = $index < 4;

            $registration = Registration::query()->updateOrCreate(
                ['event_id' => $past->id, 'user_id' => $student->id],
                [
                    'status' => $checkedIn ? RegistrationStatus::CheckedIn : RegistrationStatus::Registered,
                    'registered_at' => Carbon::now()->subWeeks(3)->subDays(3),
                    'checked_in_at' => $checkedIn ? Carbon::now()->subWeeks(3)->setTime(8, 20 + $index * 10) : null,
                    'checked_in_by' => $checkedIn ? $officer->id : null,
                    'check_in_method' => $checkedIn ? 'scan' : null,
                ],
            );

            if ($checkedIn && $index < count($ratings)) {
                EventFeedback::query()->updateOrCreate(
                    ['registration_id' => $registration->id],
                    ['rating' => $ratings[$index], 'comment' => $comments[$index]],
                );
            }
        }

        // Split the past event into a morning and an afternoon track so the
        // session attendance views have data to show.
        $opening = EventSession::query()->updateOrCreate(
            ['event_id' => $past->id, 'title' => 'Opening Ceremony'],
            [
                'venue' => 'University Grounds',
                'starts_at' => Carbon::now()->subWeeks(3)->setTime(8, 0),
                'ends_at' => Carbon::now()->subWeeks(3)->setTime(10, 0),
                'is_required' => true,
                'sort_order' => 1,
            ],
        );

        $awarding = EventSession::query()->updateOrCreate(
            ['event_id' => $past->id, 'title' => 'Awarding Ceremony'],
            [
                'venue' => 'University Grounds',
                'starts_at' => Carbon::now()->subWeeks(3)->setTime(15, 0),
                'ends_at' => Carbon::now()->subWeeks(3)->setTime(17, 0),
                'is_required' => true,
                'sort_order' => 2,
            ],
        );

        $pastCheckedIn = $past->registrations()
            ->where('status', RegistrationStatus::CheckedIn->value)
            ->get();

        foreach ($pastCheckedIn as $index => $registration) {
            foreach ([[$opening, 20], [$awarding, 5]] as [$session, $minutesAfterStart]) {
                SessionAttendance::query()->updateOrCreate(
                    [
                        'event_session_id' => $session->id,
                        'registration_id' => $registration->id,
                    ],
                    [
                        'checked_in_at' => $session->starts_at->copy()->addMinutes($minutesAfterStart + $index * 3),
                        'checked_in_by' => $officer->id,
                        'check_in_method' => 'scan',
                    ],
                );
            }
        }
    }

    /**
     * A stable identifier for a demo inbox notification.
     */
    private function notificationId(User $user): string
    {
        return sprintf('00000000-0000-4000-8000-%012d', $user->id);
    }

    /**
     * Find or create a demo account with the given role.
     */
    private function user(string $name, string $email, UserRole $role): User
    {
        $user = User::query()->firstOrCreate(
            ['email' => $email],
            ['name' => $name, 'password' => 'password'],
        );

        $user->role = $role;
        $user->is_active = true;
        $user->email_verified_at ??= Carbon::now();
        $user->save();

        return $user;
    }
}
