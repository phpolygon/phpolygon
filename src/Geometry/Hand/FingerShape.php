<?php

declare(strict_types=1);

namespace PHPolygon\Geometry\Hand;

use PHPolygon\Math\Vec3;

/**
 * One digit of a {@see HandShape}: where its first joint sits and how it runs
 * from there. Coordinates are those of {@see HandMesh} (wrist at the origin,
 * fingers toward −Y, palm toward +X, thumb toward +Z), in metres and radians.
 *
 * A finger has three segments (joints: knuckle, middle, end), a thumb two plus
 * its metacarpal inside the ball of the thumb – both are simply a chain of
 * segments, so $lengths, $directions and $radii decide which it is.
 */
final class FingerShape
{
    /**
     * @param Vec3        $root       Centre of the first joint.
     * @param list<float> $lengths    Segment lengths, root to tip.
     * @param list<Vec3>  $directions Direction of each segment (normalised by the builder).
     * @param list<float> $radii      Joint radii: root, each following joint, tip (count = lengths + 1).
     * @param Vec3        $pad        Where the soft (palm) side of the digit faces; the nail sits opposite.
     * @param float       $rootDepth  How far the digit starts BEHIND the root joint, buried in the palm.
     */
    public function __construct(
        public readonly Vec3 $root,
        public readonly array $lengths,
        public readonly array $directions,
        public readonly array $radii,
        public readonly Vec3 $pad,
        public readonly float $rootDepth = 0.015,
    ) {
        if ($lengths === [] || count($directions) !== count($lengths) || count($radii) !== count($lengths) + 1) {
            throw new \InvalidArgumentException('FingerShape: needs one direction per segment and one radius more than segments');
        }
    }

    /**
     * A finger hanging from the palm: $curl is the flexion toward the palm added
     * at each joint (cumulative), $spread tilts the whole finger toward +Z (the
     * thumb side; negative = away).
     *
     * @param list<float> $lengths
     * @param list<float> $curl  One angle per segment.
     * @param list<float> $radii
     */
    public static function curled(Vec3 $root, array $lengths, array $curl, array $radii, float $spread = 0.0, float $rootDepth = 0.015): self
    {
        $directions = [];
        $flex = 0.0;
        foreach (array_keys($lengths) as $i) {
            $flex += $curl[$i] ?? 0.0;
            $directions[] = new Vec3(sin($flex), -cos($flex) * cos($spread), cos($flex) * sin($spread));
        }

        return new self($root, $lengths, $directions, $radii, new Vec3(1.0, 0.0, 0.0), $rootDepth);
    }

    /** The tip of the digit. */
    public function tip(): Vec3
    {
        $p = $this->root;
        foreach ($this->lengths as $i => $length) {
            $p = $p->add($this->directions[$i]->normalize()->mul($length));
        }

        return $p;
    }
}
