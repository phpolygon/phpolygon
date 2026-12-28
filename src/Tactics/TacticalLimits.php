<?php

declare(strict_types=1);

namespace PHPolygon\Tactics;

use PHPolygon\Math\Vec3;

/**
 * Where a game allows its fighters to be placed. Every limit is off by default.
 *
 * {@see permits()} is public so that a game can check a planned spot again at the moment it uses it, for example
 * before something appears there: an answer of the planner is a few ticks old.
 */
final class TacticalLimits
{
    /**
     * @param float $minDistance horizontal distance to keep from every observer
     * @param float $maxDistance farthest allowed from the nearest observer
     * @param list<array{float, float, float, float}> $excluded forbidden rectangles: min x, min z, max x, max z
     * @param bool $hidden no observer may see any of the body
     * @param list<float> $heights heights above the spot that make up the body
     * @param float $bodyRadius half width of the body
     */
    public function __construct(
        public readonly float $minDistance = 0.0,
        public readonly float $maxDistance = INF,
        public readonly array $excluded = [],
        public readonly bool $hidden = false,
        public readonly array $heights = [0.3, 1.0, 1.6],
        public readonly float $bodyRadius = 0.35,
    ) {}

    /** @param list<Vec3> $observers eye positions */
    public function permits(Vec3 $spot, array $observers, SightBoxes $boxes): bool
    {
        foreach ($this->excluded as [$minX, $minZ, $maxX, $maxZ]) {
            if ($spot->x >= $minX && $spot->x <= $maxX && $spot->z >= $minZ && $spot->z <= $maxZ) {
                return false;
            }
        }
        $nearest = INF;
        foreach ($observers as $eye) {
            $nearest = min($nearest, hypot($spot->x - $eye->x, $spot->z - $eye->z));
        }
        if ($observers !== [] && ($nearest < $this->minDistance || $nearest > $this->maxDistance)) {
            return false;
        }

        return !$this->hidden || $this->hiddenFrom($spot, $observers, $boxes);
    }

    /**
     * Whether no eye sees the body standing on the spot: every height, in the middle and at both sides.
     *
     * @param list<Vec3> $eyes
     */
    public function hiddenFrom(Vec3 $spot, array $eyes, SightBoxes $boxes): bool
    {
        foreach ($eyes as $eye) {
            $dx = $spot->x - $eye->x;
            $dz = $spot->z - $eye->z;
            $length = max(1e-6, hypot($dx, $dz));
            $sideX = -$dz / $length * $this->bodyRadius;
            $sideZ = $dx / $length * $this->bodyRadius;
            foreach ($this->heights as $height) {
                foreach ([0.0, 1.0, -1.0] as $side) {
                    if (!$boxes->blocksSegment(
                        $eye->x, $eye->y, $eye->z,
                        $spot->x + $sideX * $side, $spot->y + $height, $spot->z + $sideZ * $side,
                    )) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /** @return array{float, float, list<array{float, float, float, float}>, bool, list<float>, float} */
    public function toArray(): array
    {
        return [$this->minDistance, $this->maxDistance, $this->excluded, $this->hidden, $this->heights, $this->bodyRadius];
    }

    /** @param array{float, float, list<array{float, float, float, float}>, bool, list<float>, float} $data */
    public static function fromArray(array $data): self
    {
        return new self(...$data);
    }
}
