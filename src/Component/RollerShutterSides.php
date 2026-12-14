<?php

declare(strict_types=1);

namespace PHPolygon\Component;

/** From which side bodies open a {@see RollerShutter} by coming near. */
enum RollerShutterSides: string
{
    case Both = 'both';
    /** The side of the gate's local +Z (the normal of a layout opening). */
    case Front = 'front';
    case Back = 'back';
}
