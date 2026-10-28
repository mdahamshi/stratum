<?php

namespace App\Enums;

enum DeploymentPhase: string
{
    case VOLUMES = 'volumes';
    case DUMPS = 'dumps';
    case IMAGES = 'images';
    case START = 'start';

    public function label(): string
    {
        return match ($this) {
            self::VOLUMES => __('Volumes'),
            self::DUMPS => __('Dumps'),
            self::IMAGES => __('Images'),
            self::START => __('Start'),
        };
    }
}
