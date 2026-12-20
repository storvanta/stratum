<?php

namespace App\Enums;

enum DataNature: string
{
    case PERSISTENT = 'persistent';
    case REGENERATABLE = 'regeneratable';
    case DERIVED = 'derived';
    case NOT_BACKABLE = 'not_backable';
    case UNRESOLVED = 'unresolved';

    public function label(): string
    {
        return match ($this) {
            self::PERSISTENT => 'Persistent',
            self::REGENERATABLE => 'Regeneratable',
            self::DERIVED => 'Derived',
            self::NOT_BACKABLE => 'Not backable',
            self::UNRESOLVED => 'Unresolved',
        };
    }

    public function badgeColor(): string
    {
        return match ($this) {
            self::PERSISTENT => 'teal',
            self::REGENERATABLE => 'amber',
            self::DERIVED => 'zinc',
            self::NOT_BACKABLE => 'zinc',
            self::UNRESOLVED => 'red',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::PERSISTENT => 'archive-box',
            self::REGENERATABLE => 'arrow-path',
            self::DERIVED => 'cube-transparent',
            self::NOT_BACKABLE => 'minus-circle',
            self::UNRESOLVED => 'exclamation-circle',
        };
    }

    /**
     * The CSS token class for this data nature (tokenClass).
     */
    public function tokenClass(): string
    {
        return match ($this) {
            self::PERSISTENT => 'text-nature-persistent',
            self::REGENERATABLE => 'text-nature-regeneratable',
            self::DERIVED => 'text-nature-derived',
            self::NOT_BACKABLE => 'text-nature-not-backable',
            self::UNRESOLVED => 'text-nature-unresolved',
        };
    }
}
