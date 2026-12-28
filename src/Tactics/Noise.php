<?php

declare(strict_types=1);

namespace PHPolygon\Tactics;

use PHPolygon\Component\Team;
use PHPolygon\Math\Vec3;

/** Something that can be heard: a shot, a step, a falling crate. */
final class Noise
{
    public function __construct(
        public readonly Vec3 $position,
        /** How far it carries. */
        public readonly float $radius,
        /** Suspicion it causes; 1 raises the alarm at once. */
        public readonly float $strength = 1.0,
        /** The side that made it, whose own ears ignore it; null = heard by everybody. */
        public readonly ?Team $team = null,
    ) {}
}
