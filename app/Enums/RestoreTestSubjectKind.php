<?php

namespace App\Enums;

enum RestoreTestSubjectKind: string
{
    case Stack = 'stack';
    case Application = 'application';
}
