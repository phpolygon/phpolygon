<?php

declare(strict_types=1);

namespace PHPolygon\Transport;

/** What a route follower does at the end of its route. */
enum RouteEnd: string
{
    /** Stop there for good. */
    case Once = 'once';
    /** Go round: the polyline is closed (its last point repeats the first). */
    case Loop = 'loop';
    /** Drive back the same way, serving the stops in reverse order. */
    case PingPong = 'ping_pong';
}
