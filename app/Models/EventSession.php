<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\EventSessionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $event_id
 * @property string $title
 * @property string|null $venue
 * @property Carbon $starts_at
 * @property Carbon|null $ends_at
 * @property bool $is_required
 * @property int $sort_order
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read int|null $attendance_count
 * @property-read Event $event
 */
#[Fillable(['event_id', 'title', 'venue', 'starts_at', 'ends_at', 'is_required', 'sort_order'])]
class EventSession extends Model
{
    /** @use HasFactory<EventSessionFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'is_required' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * @return HasMany<SessionAttendance, $this>
     */
    public function attendance(): HasMany
    {
        return $this->hasMany(SessionAttendance::class);
    }

    /**
     * @param  Builder<EventSession>  $query
     */
    public function scopeOrdered(Builder $query): void
    {
        $query->orderBy('sort_order')->orderBy('starts_at')->orderBy('id');
    }

    /**
     * @param  Builder<EventSession>  $query
     */
    public function scopeRequired(Builder $query): void
    {
        $query->where('is_required', true);
    }

    /**
     * The venue printed for this session, falling back to the event venue.
     */
    public function effectiveVenue(): string
    {
        $venue = trim((string) $this->venue);

        return $venue !== '' ? $venue : $this->event->venue;
    }

    /**
     * The moment the session scanner starts accepting check-ins.
     */
    public function checkInOpensAt(): CarbonInterface
    {
        return $this->starts_at->copy()->subHour();
    }

    /**
     * The moment the session scanner stops accepting check-ins.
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

    public function attendedCount(): int
    {
        return $this->attendance()->count();
    }
}
