<?php

namespace App\Enums;

enum UserRole: string
{
    case Admin = 'admin';
    case Organizer = 'organizer';
    case Officer = 'officer';
    case Student = 'student';

    /**
     * The full, human readable name of the role.
     */
    public function label(): string
    {
        return match ($this) {
            self::Admin => 'System Administrator',
            self::Organizer => 'Event Organizer',
            self::Officer => 'Attendance Officer',
            self::Student => 'Student',
        };
    }

    /**
     * The short name used in tables and badges.
     */
    public function shortLabel(): string
    {
        return match ($this) {
            self::Admin => 'Admin',
            self::Organizer => 'Organizer',
            self::Officer => 'Officer',
            self::Student => 'Student',
        };
    }

    /**
     * The Flux badge color that matches the role.
     */
    public function color(): string
    {
        return match ($this) {
            self::Admin => 'purple',
            self::Organizer => 'blue',
            self::Officer => 'amber',
            self::Student => 'zinc',
        };
    }

    /**
     * The roles that may be assigned through the user management screen.
     *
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
