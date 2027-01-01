<?php

declare(strict_types=1);

namespace PHPolygon\Motion;

/** Which turns of the path a standing vehicle takes out of the scenery, see {@see PassingTrack}. */
enum PassingFrame
{
    /** None: the scenery only slides. */
    case Fixed;
    /** The heading: the vehicle turns with the path and stays level, slopes are climbed with a flat floor. */
    case Heading;
    /** Heading and slope: the vehicle lies along the path. */
    case Full;
}
