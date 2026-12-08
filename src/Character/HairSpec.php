<?php

declare(strict_types=1);

namespace PHPolygon\Character;

/**
 * Hair as a shell over the scalp, from the crown down to a hairline that runs
 * from the forehead round to the nape (heights relative to the head centre).
 */
final readonly class HairSpec
{
    public function __construct(
        /** How far the shell stands off the scalp. */
        public float $thickness = 0.014,
        public float $hairlineFront = 0.068,
        public float $hairlineBack = -0.047,
        /** The fringe dips toward +X by this much (a soft side parting). */
        public float $sideSweep = 0.012,
        /** How much of the thickness is gone at the edge (0..1). */
        public float $edgeTaper = 0.55,
        /** How far the lip under the edge tucks into the scalp. */
        public float $lipTuck = 0.006,
        public int $segments = 24,
        public int $rings = 9,
    ) {}
}
