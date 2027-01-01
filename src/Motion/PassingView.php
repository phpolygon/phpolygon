<?php

declare(strict_types=1);

namespace PHPolygon\Motion;

use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;

/**
 * The scenery of a {@see PassingTrack} at one moment: a rigid move from authored to shown coordinates.
 * Apply it to every piece that passes, or once to the entity that parents them all.
 */
final class PassingView
{
    /**
     * @param Vec3        $from authored point that is shown at `$to`
     * @param ?Quaternion $turn rotation about that point, null for none
     */
    public function __construct(
        private readonly Vec3 $from,
        private readonly Vec3 $to,
        private readonly ?Quaternion $turn,
    ) {}

    /** Where an authored world position is shown. */
    public function point(Vec3 $position): Vec3
    {
        $local = new Vec3($position->x - $this->from->x, $position->y - $this->from->y, $position->z - $this->from->z);
        if ($this->turn !== null) {
            $local = $this->turn->rotateVec3($local);
        }

        return new Vec3($this->to->x + $local->x, $this->to->y + $local->y, $this->to->z + $local->z);
    }

    /** How an authored world rotation is shown. */
    public function turn(Quaternion $rotation): Quaternion
    {
        return $this->turn !== null ? $this->turn->multiply($rotation) : $rotation;
    }
}
