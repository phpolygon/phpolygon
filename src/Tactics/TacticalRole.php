<?php

declare(strict_types=1);

namespace PHPolygon\Tactics;

/** What a fighter is sent to do. */
enum TacticalRole: string
{
    /** A spot the threat cannot see, with a step aside from which it can. */
    case Cover = 'cover';
    /** Round to the side of the threat, with a line of fire. */
    case Flank = 'flank';
    /** Out of everybody's sight, waiting where the threat is expected to come by. */
    case Ambush = 'ambush';
    /** A look around the last known position. */
    case Search = 'search';
}
