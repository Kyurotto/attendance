<?php

namespace App\Support;

use App\Enums\RegistrationStatus;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\EventSession;
use App\Models\Registration;
use App\Models\SessionAttendance;
use App\Models\Student;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class AttendanceScanner
{
    /**
     * @return array{ok:bool,status:string,message:string,student?:Student,registration?:Registration,attendance?:SessionAttendance|null}
     */
    public function recordEvent(Event $event, string $identifier, User $scanner, ?EventSession $session = null): array
    {
        $registration = $this->resolveRegistration($event, $identifier);
        if (! $registration) {
            return $this->fail('not_found', __('No matching student/registration found for this QR/token/student number.'));
        }

        $student = $registration->user?->student;

        if ($session !== null) {
            if ($session->event_id !== $event->id) {
                return $this->fail('invalid', __('Selected session does not belong to this event.'), $student, $registration);
            }

            return $this->recordSession($session, $registration, $scanner);
        }

        return $this->recordEventRegistration($event, $registration, $scanner);
    }

    /**
     * @return array{ok:bool,status:string,message:string,student?:Student,registration?:Registration,attendance?:SessionAttendance|null}
     */
    private function recordSession(EventSession $session, Registration $registration, User $scanner): array
    {
        if (! $registration->isActive()) {
            return $this->fail('inactive', __(':name has an inactive registration (:status).', [
                'name' => $registration->user?->name ?? 'Student',
                'status' => $registration->status->label(),
            ]), $registration->user?->student, $registration);
        }

        $name = $registration->user?->name ?? 'Student';

        return DB::transaction(function () use ($session, $registration, $scanner, $name): array {
            $attendance = SessionAttendance::query()
                ->where('event_session_id', $session->id)
                ->where('registration_id', $registration->id)
                ->lockForUpdate()
                ->first();

            if (! $attendance) {
                if (! $session->checkInIsOpen()) {
                    return $this->fail('closed', __('Check-in is closed for this session.'), $registration->user?->student, $registration);
                }

                $attendance = SessionAttendance::query()->create([
                    'event_session_id' => $session->id,
                    'registration_id' => $registration->id,
                    'checked_in_at' => now(),
                    'checked_in_by' => $scanner->id,
                    'check_in_method' => 'qr',
                ]);

                if (! $registration->isCheckedIn()) {
                    $registration->forceFill([
                        'status' => RegistrationStatus::CheckedIn,
                        'checked_in_at' => now(),
                        'checked_in_by' => $scanner->id,
                        'check_in_method' => 'qr',
                    ])->save();
                }

                AuditLog::record('registration.checked_in', "{$name} timed in to {$session->title}.", $registration, [
                    'session_id' => $session->id,
                    'method' => 'qr',
                ]);

                return $this->ok('time_in', __(':name timed in for :session.', ['name' => $name, 'session' => $session->title]), $registration->user?->student, $registration, $attendance);
            }

            if ($attendance->checked_out_at !== null) {
                return $this->fail('duplicate', __(':name already timed out for :session.', ['name' => $name, 'session' => $session->title]), $registration->user?->student, $registration, $attendance);
            }

            $attendance->update([
                'checked_out_at' => now(),
                'checked_out_by' => $scanner->id,
            ]);

            $registration->forceFill([
                'checked_out_at' => $registration->checked_out_at ?? now(),
                'checked_out_by' => $registration->checked_out_by ?? $scanner->id,
            ])->save();

            AuditLog::record('registration.checked_out', "{$name} timed out of {$session->title}.", $registration, [
                'session_id' => $session->id,
                'method' => 'qr',
            ]);

            return $this->ok('time_out', __(':name timed out for :session.', ['name' => $name, 'session' => $session->title]), $registration->user?->student, $registration, $attendance);
        });
    }

    /**
     * @return array{ok:bool,status:string,message:string,student?:Student,registration?:Registration,attendance?:SessionAttendance|null}
     */
    private function recordEventRegistration(Event $event, Registration $registration, User $scanner): array
    {
        $name = $registration->user?->name ?? 'Student';

        if (! $registration->isActive()) {
            return $this->fail('inactive', __(':name has an inactive registration (:status).', [
                'name' => $name,
                'status' => $registration->status->label(),
            ]), $registration->user?->student, $registration);
        }

        return DB::transaction(function () use ($event, $registration, $scanner, $name): array {
            $registration = Registration::query()->whereKey($registration->id)->lockForUpdate()->firstOrFail();

            if (! $registration->isCheckedIn()) {
                if (! $event->checkInIsOpen()) {
                    return $this->fail('closed', __('Check-in is closed for this event.'), $registration->user?->student, $registration);
                }

                $registration->forceFill([
                    'status' => RegistrationStatus::CheckedIn,
                    'checked_in_at' => now(),
                    'checked_in_by' => $scanner->id,
                    'check_in_method' => 'qr',
                ])->save();

                AuditLog::record('registration.checked_in', "{$name} timed in to {$event->title}.", $registration, ['method' => 'qr']);

                return $this->ok('time_in', __(':name timed in for :event.', ['name' => $name, 'event' => $event->title]), $registration->user?->student, $registration);
            }

            if ($registration->checked_out_at !== null) {
                return $this->fail('duplicate', __(':name already timed out for this event.', ['name' => $name]), $registration->user?->student, $registration);
            }

            $registration->forceFill([
                'checked_out_at' => now(),
                'checked_out_by' => $scanner->id,
            ])->save();

            AuditLog::record('registration.checked_out', "{$name} timed out of {$event->title}.", $registration, ['method' => 'qr']);

            return $this->ok('time_out', __(':name timed out for :event.', ['name' => $name, 'event' => $event->title]), $registration->user?->student, $registration);
        });
    }

    public function findStudent(string $identifier): ?Student
    {
        $identifier = trim($identifier);
        if ($identifier === '') {
            return null;
        }

        return Student::query()
            ->with(['user', 'division', 'department'])
            ->where('qr_token', $identifier)
            ->orWhere('student_no', $identifier)
            ->first();
    }

    private function resolveRegistration(Event $event, string $identifier): ?Registration
    {
        $identifier = trim($identifier);
        if ($identifier === '') {
            return null;
        }

        $registration = Registration::query()
            ->with(['user.student'])
            ->where('event_id', $event->id)
            ->where('qr_token', $identifier)
            ->first();

        if ($registration) {
            return $registration;
        }

        $student = $this->findStudent($identifier);
        if (! $student) {
            return null;
        }

        $registration = Registration::query()
            ->with(['user.student'])
            ->where('event_id', $event->id)
            ->where('user_id', $student->user_id)
            ->first();

        if ($registration) {
            return $registration;
        }

        // Follow event walk-in rule: only create when event has capacity.
        if (! $event->hasCapacity()) {
            return null;
        }

        $registration = Registration::query()->create([
            'event_id' => $event->id,
            'user_id' => $student->user_id,
            'status' => RegistrationStatus::Registered,
            'registered_at' => now(),
        ]);

        AuditLog::record('registration.walk_in', "{$student->user?->name} was registered as walk-in during scan for {$event->title}.", $registration, [
            'method' => 'qr',
            'source' => 'admin_scan',
        ]);

        return $registration->load(['user.student']);
    }

    /**
     * @return array{ok:bool,status:string,message:string,student?:Student,registration?:Registration,attendance?:SessionAttendance|null}
     */
    private function ok(string $status, string $message, ?Student $student = null, ?Registration $registration = null, ?SessionAttendance $attendance = null): array
    {
        return ['ok' => true, 'status' => $status, 'message' => $message, 'student' => $student, 'registration' => $registration, 'attendance' => $attendance];
    }

    /**
     * @return array{ok:bool,status:string,message:string,student?:Student,registration?:Registration,attendance?:SessionAttendance|null}
     */
    private function fail(string $status, string $message, ?Student $student = null, ?Registration $registration = null, ?SessionAttendance $attendance = null): array
    {
        return ['ok' => false, 'status' => $status, 'message' => $message, 'student' => $student, 'registration' => $registration, 'attendance' => $attendance];
    }
}
