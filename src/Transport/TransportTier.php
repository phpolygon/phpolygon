<?php

declare(strict_types=1);

namespace PHPolygon\Transport;

/** Which equipment a transport runs with. The game decides which one applies. */
enum TransportTier: string
{
    case Manual = 'manual';
    case Machine = 'machine';
}
