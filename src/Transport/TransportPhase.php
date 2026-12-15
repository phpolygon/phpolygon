<?php

declare(strict_types=1);

namespace PHPolygon\Transport;

enum TransportPhase: string
{
    case Load = 'load';
    case Drive = 'drive';
    case Unload = 'unload';
    case Return = 'return';
    case Done = 'done';
}
