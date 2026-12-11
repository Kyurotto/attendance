<?php

namespace App\Models;

use Database\Factories\CertificateFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property int $registration_id
 * @property string $verification_code
 * @property Carbon $issued_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Registration $registration
 */
#[Fillable(['registration_id', 'verification_code', 'issued_at'])]
class Certificate extends Model
{
    /** @use HasFactory<CertificateFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'issued_at' => 'datetime',
        ];
    }

    /**
     * Generate a unique, human-readable verification code.
     */
    public static function generateCode(): string
    {
        do {
            $code = implode('-', str_split(Str::upper(Str::random(12)), 4));
        } while (static::query()->where('verification_code', $code)->exists());

        return $code;
    }

    /**
     * @return BelongsTo<Registration, $this>
     */
    public function registration(): BelongsTo
    {
        return $this->belongsTo(Registration::class);
    }

    /**
     * The public URL used to confirm this certificate.
     */
    public function verificationUrl(): string
    {
        return route('certificates.verify', ['code' => $this->verification_code]);
    }
}
