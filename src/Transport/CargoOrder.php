<?php

declare(strict_types=1);

namespace PHPolygon\Transport;

/** In which order a transport takes its items up and puts them down. Slots are numbered bottom up. */
enum CargoOrder: string
{
    /**
     * Last loaded, first unloaded: items are taken from the top of the source, put on the carrier
     * bottom up, taken off top first and built up bottom up at the destination. Right for stacks.
     */
    case Stack = 'stack';
    /** First loaded, first unloaded, slot n to slot n: a roll-through bed, items side by side. */
    case Queue = 'queue';
}
