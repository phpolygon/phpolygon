<?php

declare(strict_types=1);

namespace PHPolygon\Component;

/** What a {@see RollerShutter} gate's moving leaf is: a curtain that rolls into a drum, or a rigid portcullis that slides up. */
enum RollerShutterLeaf: string
{
    /** Slats that shrink into the drum above the opening: the visible curtain gets shorter as the gate opens. */
    case Slats = 'slats';

    /**
     * A rigid grid of bars that keeps its shape and slides up (into a slot the game's architecture provides): vertical bars with
     * spikes, horizontal rails. The entity's origin is the leaf's bottom edge; the part above the opening stays drawn unless
     * {@see RollerShutter::$hideWhenOpen} hides it. Behaves exactly like the curtain otherwise: triggers, delays, locking,
     * obstruction policies and what happens to bodies.
     */
    case Portcullis = 'portcullis';
}
