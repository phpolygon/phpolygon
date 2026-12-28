<?php

declare(strict_types=1);

namespace PHPolygon\Tactics;

use PHPolygon\Math\Vec3;

/** Where the planner sends one member. */
final class TacticalSpot
{
    public function __construct(
        public readonly TacticalRole $role,
        public readonly Vec3 $position,
        /** A few steps aside, from where the threat (or an expected point) can be seen; null when there is none. */
        public readonly ?Vec3 $peek = null,
    ) {}
}
