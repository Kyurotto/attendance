<?php

namespace App\Models;

use App\Enums\CertificateTemplate;
use App\Enums\EventRegistrationMode;
use App\Enums\EventStatus;
use App\Enums\UserRole;
use Carbon\CarbonInterface;
use Database\Factories\EventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property int $organizer_id
 * @property string $title
 * @property string $slug
 * @property string|null $description
 * @property string|null $poster_path
 * @property CertificateTemplate|null $certificate_template
 * @property string|null $certificate_issuer
 * @property string|null $certificate_logo_path
 * @property string|null $certificate_signature_path
 * @property string $venue
 * @property Carbon $starts_at
 * @property Carbon|null $ends_at
 * @property Carbon|null $registration_deadline
 * @property int|null $max_participants
 * @property EventRegistrationMode $registration_mode
 * @property string|null $public_token
 * @property EventStatus $status
 * @property Carbon|null $submitted_at
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property string|null $rejection_reason
 */
#[Fillable([
    'organizer_id',
    'title',
    'slug',
    'description',
    'poster_path',
    'certificate_template',
    'certificate_issuer',
    'certificate_logo_path',
    'certificate_signature_path',
    'venue',
    'starts_at',
    'ends_at',
    'registration_deadline',
    'max_participants',
    'registration_mode',
    'public_token',
    'status',
    'submitted_at',
    'approved_by',
    'approved_at',
    'rejection_reason',
])]
class Event extends Model
{
    /** @use HasFactory<EventFactory> */
    use HasFactory, SoftDeletes;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => EventStatus::class,
            'certificate_template' => CertificateTemplate::class,
            'registration_mode' => EventRegistrationMode::class,
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'registration_deadline' => 'datetime',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'max_participants' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function organizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'organizer_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * The attendance officers assigned to the event.
     *
     * @return BelongsToMany<User, $this>
     */
    public function officers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'event_officer')->withTimestamps();
    }

    /**
     * The registrations for this event.
     *
     * @return HasMany<Registration, $this>
     */
    public function registrations(): HasMany
    {
        return $this->hasMany(Registration::class);
    }

    /**
     * The sessions (tracks) of this event, in display order.
     *
     * @return HasMany<EventSession, $this>
     */
    public function sessions(): HasMany
    {
        return $this->hasMany(EventSession::class)->ordered();
    }

    /**
     * The announcements published for this event.
     *
     * @return HasMany<Announcement, $this>
     */
    public function announcements(): HasMany
    {
        return $this->hasMany(Announcement::class)->latest('published_at');
    }

    /**
     * The feedback left by attendees of this event.
     *
     * @return HasManyThrough<EventFeedback, Registration, $this>
     */
    public function feedback(): HasManyThrough
    {
        return $this->hasManyThrough(EventFeedback::class, Registration::class, 'event_id', 'registration_id');
    }

    /**
     * @param  Builder<Event>  $query
     */
    public function scopePending(Builder $query): void
    {
        $query->where('status', EventStatus::Pending);
    }

    /**
     * @param  Builder<Event>  $query
     */
    public function scopePublished(Builder $query): void
    {
        $query->where('status', EventStatus::Published);
    }

    /**
     * Limit the query to events that have not finished yet.
     *
     * Mirrors checkInClosesAt() in SQL: an event with no end time is treated
     * as running for four hours after it starts.
     *
     * @param  Builder<Event>  $query
     */
    public function scopeNotEnded(Builder $query): void
    {
        $now = Carbon::now();

        $query->where(function (Builder $query) use ($now): void {
            $query->where('ends_at', '>=', $now)
                ->orWhere(fn (Builder $query) => $query
                    ->whereNull('ends_at')
                    ->where('starts_at', '>=', $now->copy()->subHours(4)));
        });
    }

    public function isEditable(?User $user = null): bool
    {
        if ($this->status->isEditable()) {
            return true;
        }

        // Allow admins, organizers, and officers to edit Published events
        if ($this->status === EventStatus::Published && $user !== null) {
            return $this->canManageAttendance($user);
        }

        return false;
    }

    /**
     * Determine whether the given user may manage this event.
     */
    public function isManagedBy(User $user): bool
    {
        return $user->hasRole(UserRole::Admin) || $this->organizer_id === $user->id;
    }

    /**
     * Determine whether the given user may manage attendance for this event.
     */
    public function canManageAttendance(User $user): bool
    {
        return $this->isManagedBy($user)
            || $this->officers()->whereKey($user->getKey())->exists();
    }

    /**
     * Determine whether the event is visible to the given user.
     */
    public function isVisibleTo(User $user): bool
    {
        return $this->status === EventStatus::Published
            || $this->isManagedBy($user)
            || $this->officers()->whereKey($user->getKey())->exists();
    }

    /**
     * The moment self-registration closes: the deadline, capped at the start time.
     */
    public function registrationClosesAt(): CarbonInterface
    {
        $deadline = $this->registration_deadline ?? $this->starts_at;

        return $deadline->lessThanOrEqualTo($this->starts_at) ? $deadline : $this->starts_at;
    }

    public function registrationIsOpen(): bool
    {
        return $this->status === EventStatus::Published
            && Carbon::now()->lessThanOrEqualTo($this->registrationClosesAt());
    }

    /**
     * The registration mode chosen for this event.
     */
    public function registrationMode(): EventRegistrationMode
    {
        return $this->registration_mode ?? EventRegistrationMode::Members;
    }

    /**
     * Determine whether this event accepts signups from a public link.
     */
    public function hasPublicLink(): bool
    {
        return $this->registrationMode()->isPublic();
    }

    /**
     * The public signup URL, when the event accepts one.
     */
    public function publicRegistrationUrl(): ?string
    {
        if (! $this->hasPublicLink() || $this->public_token === null) {
            return null;
        }

        return route('events.join', ['token' => $this->public_token]);
    }

    /**
     * Generate a unique token for the public signup link.
     */
    public static function generatePublicToken(): string
    {
        do {
            $token = Str::random(48);
        } while (static::withTrashed()->where('public_token', $token)->exists());

        return $token;
    }

    /**
     * Make sure the event has a public token, generating one when needed.
     */
    public function ensurePublicToken(): string
    {
        $this->public_token ??= static::generatePublicToken();

        return $this->public_token;
    }

    /**
     * Replace the public token, invalidating any previously shared link.
     */
    public function regeneratePublicToken(): string
    {
        $this->public_token = static::generatePublicToken();

        return $this->public_token;
    }

    /**
     * The moment the QR scanner starts accepting check-ins.
     */
    public function checkInOpensAt(): CarbonInterface
    {
        return $this->starts_at->copy()->subHour();
    }

    /**
     * The moment the QR scanner stops accepting check-ins.
     */
    public function checkInClosesAt(): CarbonInterface
    {
        return $this->ends_at?->copy() ?? $this->starts_at->copy()->addHours(4);
    }

    public function checkInIsOpen(): bool
    {
        $now = Carbon::now();

        return $now->greaterThanOrEqualTo($this->checkInOpensAt())
            && $now->lessThanOrEqualTo($this->checkInClosesAt());
    }

    /**
     * Determine whether the event itself has finished.
     *
     * When no end time is set the event is treated as running for the
     * same window during which check-in is allowed.
     */
    public function hasEnded(): bool
    {
        return $this->checkInClosesAt()->isPast();
    }

    /**
     * The number of attendees occupying a slot (registered or checked in).
     */
    public function registeredCount(): int
    {
        return $this->registrations()->active()->count();
    }

    public function checkedInCount(): int
    {
        return $this->registrations()->checkedIn()->count();
    }

    public function waitlistedCount(): int
    {
        return $this->registrations()->waitlisted()->count();
    }

    public function hasCapacity(): bool
    {
        return $this->max_participants === null
            || $this->registeredCount() < $this->max_participants;
    }

    /**
     * Determine whether any public signups are waiting for approval.
     */
    public function hasPendingRegistrations(): bool
    {
        return $this->registrations()->pending()->exists();
    }

    /**
     * Determine whether this event is split into sessions.
     */
    public function hasSessions(): bool
    {
        return $this->sessions()->exists();
    }

    /**
     * The number of sessions an attendee must attend for a certificate.
     */
    public function requiredSessionCount(): int
    {
        return $this->sessions()->required()->count();
    }

    /**
     * The certificate layout chosen for this event.
     */
    public function certificateTemplate(): CertificateTemplate
    {
        return $this->certificate_template ?? CertificateTemplate::Classic;
    }

    /**
     * The eyebrow line printed above the certificate title.
     */
    public function certificateIssuer(): string
    {
        $issuer = trim((string) $this->certificate_issuer);

        return $issuer !== '' ? $issuer : 'Campus Event Attendance';
    }
}
