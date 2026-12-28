<?php

declare(strict_types=1);

namespace PHPolygon\Tactics;

use PHPolygon\Math\Vec3;

/** One fighter of the squad a {@see TacticalQuery} plans for. */
final class TacticalMember
{
    public function __construct(
        public readonly string $key,
        public readonly Vec3 $position,
        /** Null lets the planner decide. */
        public readonly ?TacticalRole $role = null,
    ) {}
}
