<?php

namespace App\Support;

use App\Enums\RegistrationStatus;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\Registration;
use App\Notifications\WaitlistPromoted;
use Illuminate\Support\Facades\DB;

/**
 * Moves waitlisted attendees into confirmed slots as space becomes available.
 *
 * Every promotion locks the event row first and the registration second so
 * concurrent cancellations cannot hand the same free slot to two attendees.
 */
final class WaitlistPromoter
{
    /**
     * Attempt to promote a specific waitlisted registration.
     *
     * Returns false when the registration is no longer waitlisted or the
     * event has filled up in the meantime.
     */
    public function promote(Registration $registration): bool
    {
        return DB::transaction(function () use ($registration): bool {
            $event = Event::query()
                ->whereKey($registration->event_id)
                ->lockForUpdate()
                ->firstOrFail();

            $registration = Registration::query()
                ->whereKey($registration->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            return $this->promoteLocked($event, $registration, automatic: false) !== null;
        });
    }

    /**
     * Promote the longest-waiting attendee when the event has a free slot.
     */
    public function promoteNext(Event $event): ?Registration
    {
        return DB::transaction(function () use ($event): ?Registration {
            $event = Event::query()
                ->whereKey($event->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $registration = $event->registrations()
                ->waitlisted()
                ->orderBy('id')
                ->lockForUpdate()
                ->first();

            if ($registration === null) {
                return null;
            }

            return $this->promoteLocked($event, $registration, automatic: true);
        });
    }

    /**
     * Confirm a locked waitlisted registration and notify the attendee.
     */
    private function promoteLocked(Event $event, Registration $registration, bool $automatic): ?Registration
    {
        if (! $registration->isWaitlisted() || ! $event->hasCapacity()) {
            return null;
        }

        $registration->forceFill([
            'status' => RegistrationStatus::Registered,
            'registered_at' => now(),
        ])->save();

        AuditLog::record(
            'registration.promoted',
            "{$registration->user->name} was promoted from the waitlist for {$event->title}.",
            $registration,
            ['source' => $automatic ? 'automatic' : 'manual'],
        );

        $registration->user->notify(new WaitlistPromoted($registration));

        return $registration;
    }
}
