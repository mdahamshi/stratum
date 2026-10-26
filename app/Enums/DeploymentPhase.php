<?php

namespace App\Enums;

enum DeploymentPhase: string
{
    case VOLUMES = 'volumes';
    case DUMPS = 'dumps';
    case IMAGES = 'images';
    case START = 'start';
}
