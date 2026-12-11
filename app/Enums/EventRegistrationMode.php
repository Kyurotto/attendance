<?php

namespace App\Enums;

enum EventRegistrationMode: string
{
    case Members = 'members';
    case Public = 'public';
    case Approval = 'approval';

    public function label(): string
    {
        return match ($this) {
            self::Members => 'Members only',
            self::Public => 'Public link',
            self::Approval => 'Public link with approval',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Members => 'Only signed-in students can register from the event page.',
            self::Public => 'Anyone with the link can create an account and register immediately.',
            self::Approval => 'Anyone with the link can sign up, but an organizer or officer must approve them.',
        };
    }

    /**
     * The Flux badge color that matches the mode.
     */
    public function color(): string
    {
        return match ($this) {
            self::Members => 'zinc',
            self::Public => 'blue',
            self::Approval => 'amber',
        };
    }

    /**
     * Determine whether a public signup link is available.
     */
    public function isPublic(): bool
    {
        return $this !== self::Members;
    }

    /**
     * Determine whether public signups wait for approval.
     */
    public function requiresApproval(): bool
    {
        return $this === self::Approval;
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
