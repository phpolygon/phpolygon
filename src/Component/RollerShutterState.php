<?php

declare(strict_types=1);

namespace PHPolygon\Component;

/** What the curtain of a {@see RollerShutter} is doing. */
enum RollerShutterState
{
    case Closed;
    case Opening;
    case Open;
    case Closing;
    /** Wants to close and holds its place because something is in the way ({@see RollerShutterObstruction::Stop}). */
    case Blocked;
}
