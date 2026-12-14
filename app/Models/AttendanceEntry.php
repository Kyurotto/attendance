<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One time in / time out cycle for an event day: the morning or the afternoon.
 *
 * @property int $id
 * @property int $event_id
 * @property int $registration_id
 * @property string $period
 * @property Carbon $timed_in_at
 * @property int|null $timed_in_by
 * @property Carbon|null $timed_out_at
 * @property int|null $timed_out_by
 * @property string $method
 * @property-read Event $event
 * @property-read Registration $registration
 */
#[Fillable([
    'event_id',
    'registration_id',
    'period',
    'timed_in_at',
    'timed_in_by',
    'timed_out_at',
    'timed_out_by',
    'method',
])]
class AttendanceEntry extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'timed_in_at' => 'datetime',
            'timed_out_at' => 'datetime',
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
     * @return BelongsTo<Registration, $this>
     */
    public function registration(): BelongsTo
    {
        return $this->belongsTo(Registration::class);
    }

    public function isTimedOut(): bool
    {
        return $this->timed_out_at !== null;
    }

    /**
     * The translated name of the period, for messages.
     */
    public function periodLabel(): string
    {
        return $this->period === 'afternoon' ? __('afternoon') : __('morning');
    }

    /**
     * A time in before its window opened is early.
     */
    public function isEarly(): bool
    {
        $window = $this->windowFor('in');

        return $window !== null && $this->timed_in_at->lessThan($window['opens']);
    }

    /**
     * A time in after its window closed is late.
     */
    public function isLate(): bool
    {
        $window = $this->windowFor('in');

        return $window !== null && $this->timed_in_at->greaterThan($window['closes']);
    }

    public function isEarlyTimeOut(): bool
    {
        $window = $this->windowFor('out');

        return $window !== null
            && $this->timed_out_at !== null
            && $this->timed_out_at->lessThan($window['opens']);
    }

    public function isLateTimeOut(): bool
    {
        $window = $this->windowFor('out');

        return $window !== null
            && $this->timed_out_at !== null
            && $this->timed_out_at->greaterThan($window['closes']);
    }

    /**
     * @return array{period: string, type: string, label: string, opens: Carbon, closes: Carbon}|null
     */
    private function windowFor(string $type): ?array
    {
        return collect($this->event->attendanceWindows($type))
            ->firstWhere('period', $this->period);
    }
}
