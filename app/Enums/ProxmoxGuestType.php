<?php

namespace App\Enums;

enum ProxmoxGuestType: string
{
    case VM = 'vm';
    case LXC = 'lxc';
}
