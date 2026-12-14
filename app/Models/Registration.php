<?php

namespace App\Models;

use App\Enums\RegistrationStatus;
use Database\Factories\RegistrationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property int $event_id
 * @property int $user_id
 * @property RegistrationStatus $status
 * @property string $qr_token
 * @property Carbon $registered_at
 * @property Carbon|null $checked_in_at
 * @property int|null $checked_in_by
 * @property Carbon|null $checked_out_at
 * @property int|null $checked_out_by
 * @property string|null $check_in_method
 * @property Carbon|null $reminder_sent_at
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Event $event
 * @property-read User $user
 * @property-read EventFeedback|null $feedback
 */
#[Fillable([
    'event_id',
    'user_id',
    'status',
    'qr_token',
    'registered_at',
    'checked_in_at',
    'checked_in_by',
    'checked_out_at',
    'checked_out_by',
    'check_in_method',
    'reminder_sent_at',
    'notes',
])]
class Registration extends Model
{
    /** @use HasFactory<RegistrationFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => RegistrationStatus::class,
            'registered_at' => 'datetime',
            'checked_in_at' => 'datetime',
            'checked_out_at' => 'datetime',
            'reminder_sent_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Registration $registration): void {
            $registration->qr_token ??= static::generateToken();
            $registration->registered_at ??= Carbon::now();
        });
    }

    /**
     * Generate a unique, unguessable token for the check-in QR code.
     */
    public static function generateToken(): string
    {
        do {
            $token = Str::random(48);
        } while (static::query()->where('qr_token', $token)->exists());

        return $token;
    }

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function checkedInBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_in_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function checkedOutBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_out_by');
    }

    /**
     * @return HasOne<Certificate, $this>
     */
    public function certificate(): HasOne
    {
        return $this->hasOne(Certificate::class);
    }

    /**
     * The post-event feedback left by the attendee.
     *
     * @return HasOne<EventFeedback, $this>
     */
    public function feedback(): HasOne
    {
        return $this->hasOne(EventFeedback::class);
    }

    /**
     * Determine whether the attendee may rate the event: feedback opens
     * once the event has ended and is reserved for checked-in attendees.
     */
    public function isEligibleForFeedback(): bool
    {
        return $this->isCheckedIn() && $this->event->hasEnded();
    }

    /**
     * The URL encoded in the attendee QR code.
     */
    public function qrUrl(): string
    {
        return route('checkin.show', ['token' => $this->qr_token]);
    }

    /**
     * The per-session check-ins for this registration.
     *
     * @return HasMany<SessionAttendance, $this>
     */
    public function sessionAttendance(): HasMany
    {
        return $this->hasMany(SessionAttendance::class);
    }

    /**
     * The morning and afternoon time in / time out cycles for this registration.
     *
     * @return HasMany<AttendanceEntry, $this>
     */
    public function attendanceEntries(): HasMany
    {
        return $this->hasMany(AttendanceEntry::class);
    }

    /**
     * The session IDs this attendee has been checked into.
     *
     * @return array<int, int>
     */
    public function attendedSessionIds(): array
    {
        return $this->sessionAttendance()->pluck('event_session_id')->all();
    }

    /**
     * Determine whether the attendee attended every required session.
     *
     * Events without sessions keep the original rule: a single event-level
     * check-in is enough.
     */
    public function hasCompletedRequiredSessions(): bool
    {
        if (! $this->event->hasSessions()) {
            return $this->isCheckedIn();
        }

        $required = $this->event->sessions()->required()->pluck('id');

        if ($required->isEmpty()) {
            return $this->isCheckedIn();
        }

        return $this->sessionAttendance()
            ->whereIn('event_session_id', $required)
            ->count() >= $required->count();
    }

    public function isCheckedIn(): bool
    {
        return $this->status->isCheckedIn();
    }

    public function isWaitlisted(): bool
    {
        return $this->status->isWaitlisted();
    }

    public function isPending(): bool
    {
        return $this->status->isPending();
    }

    public function isActive(): bool
    {
        return $this->status->isActive();
    }

    /**
     * Determine whether the attendee may still withdraw their registration.
     */
    public function canBeCancelled(): bool
    {
        return in_array($this->status, [
            RegistrationStatus::Pending,
            RegistrationStatus::Registered,
            RegistrationStatus::Waitlisted,
        ], true)
            && $this->event->registrationIsOpen();
    }

    /**
     * Mark the registration as checked in.
     */
    public function checkIn(User $officer, string $method, ?string $notes = null): bool
    {
        if ($this->isCheckedIn()) {
            return false;
        }

        $this->forceFill([
            'status' => RegistrationStatus::CheckedIn,
            'checked_in_at' => Carbon::now(),
            'checked_in_by' => $officer->id,
            'check_in_method' => $method,
            'notes' => $notes ?? $this->notes,
        ])->save();

        return true;
    }

    public function isCheckedOut(): bool
    {
        return $this->checked_out_at !== null;
    }

    /**
     * Mark the registration as checked out (time out).
     */
    public function checkOut(User $officer, ?string $notes = null): bool
    {
        if (! $this->isCheckedIn() || $this->isCheckedOut()) {
            return false;
        }

        $this->forceFill([
            'checked_out_at' => Carbon::now(),
            'checked_out_by' => $officer->id,
            'notes' => $notes ?? $this->notes,
        ])->save();

        return true;
    }

    /**
     * @param  Builder<Registration>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereIn('status', [
            RegistrationStatus::Registered->value,
            RegistrationStatus::CheckedIn->value,
        ]);
    }

    /**
     * @param  Builder<Registration>  $query
     */
    public function scopeCheckedIn(Builder $query): void
    {
        $query->where('status', RegistrationStatus::CheckedIn->value);
    }

    /**
     * @param  Builder<Registration>  $query
     */
    public function scopeWaitlisted(Builder $query): void
    {
        $query->where('status', RegistrationStatus::Waitlisted->value);
    }

    /**
     * @param  Builder<Registration>  $query
     */
    public function scopePending(Builder $query): void
    {
        $query->where('status', RegistrationStatus::Pending->value);
    }
}
