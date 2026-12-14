<?php

namespace App\Models;

use Database\Factories\SessionAttendanceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $event_session_id
 * @property int $registration_id
 * @property Carbon $checked_in_at
 * @property int|null $checked_in_by
 * @property Carbon|null $checked_out_at
 * @property int|null $checked_out_by
 * @property string|null $check_in_method
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read EventSession $session
 * @property-read Registration $registration
 */
#[Fillable([
    'event_session_id',
    'registration_id',
    'checked_in_at',
    'checked_in_by',
    'checked_out_at',
    'checked_out_by',
    'check_in_method',
    'notes',
])]
class SessionAttendance extends Model
{
    /** @use HasFactory<SessionAttendanceFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'checked_in_at' => 'datetime',
            'checked_out_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<EventSession, $this>
     */
    public function session(): BelongsTo
    {
        return $this->belongsTo(EventSession::class, 'event_session_id');
    }

    /**
     * @return BelongsTo<Registration, $this>
     */
    public function registration(): BelongsTo
    {
        return $this->belongsTo(Registration::class);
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

    public function isCheckedOut(): bool
    {
        return $this->checked_out_at !== null;
    }
}
