<?php

namespace App\Support;

use App\Enums\RegistrationStatus;
use App\Models\AuditLog;
use App\Models\EventSession;
use App\Models\Registration;
use App\Models\SessionAttendance;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Records attendance for one event session.
 *
 * The first session check-in also marks the registration as checked in, so
 * event-level reporting, certificates and feedback keep working for events
 * that use sessions.
 */
final class SessionCheckIn
{
    /**
     * Check an attendee into a session.
     *
     * Returns false when the attendee is already checked into this session or
     * their registration is not active.
     */
    public function record(
        EventSession $session,
        Registration $registration,
        User $officer,
        string $method,
        ?string $notes = null,
    ): bool {
        if ($session->event_id !== $registration->event_id) {
            return false;
        }

        if (! $registration->isActive()) {
            return false;
        }

        return DB::transaction(function () use ($session, $registration, $officer, $method, $notes): bool {
            $exists = SessionAttendance::query()
                ->where('event_session_id', $session->id)
                ->where('registration_id', $registration->id)
                ->lockForUpdate()
                ->exists();

            if ($exists) {
                return false;
            }

            SessionAttendance::query()->create([
                'event_session_id' => $session->id,
                'registration_id' => $registration->id,
                'checked_in_at' => now(),
                'checked_in_by' => $officer->id,
                'check_in_method' => $method,
                'notes' => $notes,
            ]);

            if (! $registration->isCheckedIn()) {
                $registration->forceFill([
                    'status' => RegistrationStatus::CheckedIn,
                    'checked_in_at' => now(),
                    'checked_in_by' => $officer->id,
                    'check_in_method' => $method,
                    'notes' => $notes ?? $registration->notes,
                ])->save();
            }

            AuditLog::record(
                'registration.checked_in',
                "{$registration->user->name} checked in to {$session->title} for {$session->event->title}.",
                $registration,
                [
                    'method' => $method,
                    'session_id' => $session->id,
                    'session' => $session->title,
                ],
            );

            return true;
        });
    }
}
