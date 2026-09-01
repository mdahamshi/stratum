<?php

namespace App\Enums;

enum DataNature: string
{
    case PERSISTENT = 'persistent';
    case REGENERATABLE = 'regeneratable';
    case DERIVED = 'derived';
    case UNRESOLVED = 'unresolved';
}
