<?php

namespace App\Enums;

enum DataNature: string
{
    case PERSISTENT = 'persistent';
    case REGENERATABLE = 'regeneratable';
    case DERIVED = 'derived';
    case UNRESOLVED = 'unresolved';

    public function label(): string
    {
        return match ($this) {
            self::PERSISTENT => 'Persistent',
            self::REGENERATABLE => 'Regeneratable',
            self::DERIVED => 'Derived',
            self::UNRESOLVED => 'Unresolved',
        };
    }

    public function badgeColor(): string
    {
        return match ($this) {
            self::PERSISTENT => 'blue',
            self::REGENERATABLE => 'amber',
            self::DERIVED => 'zinc',
            self::UNRESOLVED => 'red',
        };
    }
}
