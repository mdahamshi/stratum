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
}
