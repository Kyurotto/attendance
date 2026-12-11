<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;

final class CheckInThrottle
{
    /**
     * QR scans accepted per minute for a single attendance officer.
     */
    public const SCANS_PER_MINUTE = 60;

    /**
     * Manual check-ins (list, override, walk-in) accepted per minute.
     */
    public const MANUAL_PER_MINUTE = 30;

    /**
     * Register a QR scan attempt, returning false once the officer exceeds the limit.
     */
    public static function scan(User $user): bool
    {
        return self::attempt('checkin-scan', $user, self::SCANS_PER_MINUTE);
    }

    /**
     * Register a manual check-in attempt, returning false once the officer exceeds the limit.
     */
    public static function manual(User $user): bool
    {
        return self::attempt('checkin-manual', $user, self::MANUAL_PER_MINUTE);
    }

    private static function attempt(string $action, User $user, int $perMinute): bool
    {
        $key = "{$action}:{$user->getKey()}";

        if (RateLimiter::tooManyAttempts($key, $perMinute)) {
            return false;
        }

        RateLimiter::hit($key, 60);

        return true;
    }
}
