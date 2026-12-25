<?php

declare(strict_types=1);

namespace AIArmada\Signals\Features\Ingestion\Api;

enum HeatmapType: string
{
    case Click = 'click';
    case Rage = 'rage';
    case Dead = 'dead';
    case Scroll = 'scroll';
    case Element = 'element';
}
