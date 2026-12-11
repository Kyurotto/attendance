<?php

namespace App\Enums;

enum RegistrationStatus: string
{
    case Pending = 'pending';
    case Registered = 'registered';
    case Waitlisted = 'waitlisted';
    case CheckedIn = 'checked_in';
    case Cancelled = 'cancelled';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending approval',
            self::Registered => 'Registered',
            self::Waitlisted => 'Waitlisted',
            self::CheckedIn => 'Checked in',
            self::Cancelled => 'Cancelled',
            self::Rejected => 'Rejected',
        };
    }

    /**
     * The Flux badge color that matches the status.
     */
    public function color(): string
    {
        return match ($this) {
            self::Pending => 'purple',
            self::Registered => 'blue',
            self::Waitlisted => 'amber',
            self::CheckedIn => 'green',
            self::Cancelled => 'zinc',
            self::Rejected => 'red',
        };
    }

    /**
     * Determine whether the registration still occupies a slot.
     */
    public function isActive(): bool
    {
        return in_array($this, [self::Registered, self::CheckedIn], true);
    }

    public function isCheckedIn(): bool
    {
        return $this === self::CheckedIn;
    }

    public function isWaitlisted(): bool
    {
        return $this === self::Waitlisted;
    }

    public function isPending(): bool
    {
        return $this === self::Pending;
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }
}
