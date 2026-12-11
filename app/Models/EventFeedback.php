<?php

namespace App\Models;

use Database\Factories\EventFeedbackFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $registration_id
 * @property int $rating
 * @property string|null $comment
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Registration $registration
 */
#[Fillable(['registration_id', 'rating', 'comment'])]
class EventFeedback extends Model
{
    /** @use HasFactory<EventFeedbackFactory> */
    use HasFactory;

    /**
     * The lowest rating an attendee may give.
     */
    public const MIN_RATING = 1;

    /**
     * The highest rating an attendee may give.
     */
    public const MAX_RATING = 5;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rating' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Registration, $this>
     */
    public function registration(): BelongsTo
    {
        return $this->belongsTo(Registration::class);
    }
}
