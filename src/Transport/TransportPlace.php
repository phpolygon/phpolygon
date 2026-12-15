<?php

declare(strict_types=1);

namespace PHPolygon\Transport;

/** Where one cargo slot's item of the current trip is. */
enum TransportPlace
{
    case Source;
    case Loading;
    case Carrier;
    case Unloading;
    case Destination;
    /** The trip carries no item in this slot. */
    case None;
}
