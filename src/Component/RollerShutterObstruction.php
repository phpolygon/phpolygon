<?php

declare(strict_types=1);

namespace PHPolygon\Component;

/** What a {@see RollerShutter} does about a body in the gateway while it wants to close. */
enum RollerShutterObstruction: string
{
    /** Goes up again. */
    case Reverse = 'reverse';
    /** Holds its place until the gateway is clear. */
    case Stop = 'stop';
    /** Keeps closing, reports every body caught and damages the ones with {@see Health}. */
    case Crush = 'crush';
}
