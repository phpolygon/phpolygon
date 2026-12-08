<?php

declare(strict_types=1);

namespace PHPolygon\Component;

/**
 * Character movement state for physics-driven characters.
 */
enum CharacterState: string
{
    case Walking = 'walking';
    case Falling = 'falling';
    case Seated = 'seated';         // Coupled to a seat (chair, bench, vehicle)
    case Mounted = 'mounted';       // Coupled to a vehicle/mount
    case Animated = 'animated';     // Playing a scripted animation (no physics)
}
