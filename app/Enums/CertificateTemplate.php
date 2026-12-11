<?php

namespace App\Enums;

enum CertificateTemplate: string
{
    case Classic = 'classic';
    case Modern = 'modern';
    case Formal = 'formal';

    public function label(): string
    {
        return match ($this) {
            self::Classic => 'Classic',
            self::Modern => 'Modern',
            self::Formal => 'Formal',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Classic => 'Centred layout with a blue frame and a signature line.',
            self::Modern => 'Colour band down the left with the logo and left-aligned text.',
            self::Formal => 'Double-rule frame with a serif typeface and a restrained palette.',
        };
    }

    /**
     * The Blade view that renders this layout.
     *
     * @return view-string
     */
    public function view(): string
    {
        return 'certificates.templates.'.$this->value;
    }
}
