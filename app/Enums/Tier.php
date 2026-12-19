<?php

namespace App\Enums;

enum Tier: string
{
    case EXPLICIT = 'explicit';
    case CONFIDENT = 'confident';
    case LIKELY = 'likely';
    case UNKNOWN = 'unknown';

    public function label(): string
    {
        return match ($this) {
            self::EXPLICIT => 'Explicit',
            self::CONFIDENT => 'Confident',
            self::LIKELY => 'Likely',
            self::UNKNOWN => 'Unknown',
        };
    }

    public function badgeColor(): string
    {
        return match ($this) {
            self::EXPLICIT => 'teal',
            self::CONFIDENT => 'blue',
            self::LIKELY => 'amber',
            self::UNKNOWN => 'red',
        };
    }

    public function tokenClass(): string
    {
        return match ($this) {
            self::EXPLICIT => 'text-tier-explicit',
            self::CONFIDENT => 'text-tier-confident',
            self::LIKELY => 'text-tier-likely',
            self::UNKNOWN => 'text-tier-unknown',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::EXPLICIT => 'check-badge',
            self::CONFIDENT => 'check-circle',
            self::LIKELY => 'question-mark-circle',
            self::UNKNOWN => 'exclamation-triangle',
        };
    }
}
