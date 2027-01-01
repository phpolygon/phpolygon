<?php

declare(strict_types=1);

namespace PHPolygon\Motion;

use InvalidArgumentException;
use PHPolygon\Math\Polyline;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;

/**
 * A ride in which the vehicle stands still and the world passes it, so that whoever stands in it needs no
 * moving floor. The path is the line the vehicle travels, in world coordinates as the scenery is authored:
 * where things are when the vehicle is at `restAt` (default: the end of the path), which is also where it
 * really stands. {@see at()} answers where to show the scenery when the vehicle has travelled a distance.
 *
 * Pure: a function of the distance alone, so skipping, pausing and loading need no state. The game owns the
 * speed and writes the answers into its transforms. Endless stretches (tunnel, track) are a
 * {@see SegmentRing}; single buildings are placed once and moved with the view.
 */
final class PassingTrack
{
    private readonly float $restAt;

    private readonly float $length;

    private readonly Vec3 $restPoint;

    private readonly Quaternion $restFrame;

    /**
     * @param ?float $restAt    distance along the path where the scenery is where it was authored
     * @param float  $wheelbase length over which the vehicle takes a bend; 0 turns at once at each corner
     */
    public function __construct(
        private readonly Polyline $path,
        ?float $restAt = null,
        private readonly PassingFrame $frame = PassingFrame::Heading,
        private readonly float $wheelbase = 0.0,
    ) {
        $this->length = $path->length();
        if ($this->length <= 0.0) {
            throw new InvalidArgumentException('PassingTrack needs a path with a length.');
        }
        $this->restAt = $restAt ?? $this->length;
        $this->restPoint = $this->point($this->restAt);
        $this->restFrame = $this->frameAt($this->restAt);
    }

    public function length(): float
    {
        return $this->length;
    }

    public function restAt(): float
    {
        return $this->restAt;
    }

    /** The path point at a distance; beyond either end the path runs on straight. */
    public function point(float $distance): Vec3
    {
        $inside = max(0.0, min($this->length, $distance));
        [$point, $direction] = $this->path->sample($inside);
        $over = $distance - $inside;
        if ($over === 0.0) {
            return $point;
        }

        return new Vec3($point->x + $direction->x * $over, $point->y + $direction->y * $over, $point->z + $direction->z * $over);
    }

    /** How the scenery is shown when the vehicle has travelled `$travelled` along the path. */
    public function at(float $travelled): PassingView
    {
        if ($travelled === $this->restAt) {
            return new PassingView($this->restPoint, $this->restPoint, null);
        }
        $turn = $this->frame === PassingFrame::Fixed
            ? null
            : $this->restFrame->multiply($this->frameAt($travelled)->conjugate());

        return new PassingView($this->point($travelled), $this->restPoint, $turn);
    }

    /**
     * Where a straight piece of scenery (a length of tunnel or rail, modelled from its origin along +Z)
     * belongs, in authored coordinates: on the chord between its two ends, so neighbouring pieces meet
     * where the path bends or changes its slope. Pass the pair through a view to show it.
     *
     * @return array{0: Vec3, 1: Quaternion} position of the near end and rotation
     */
    public function piece(float $distance, float $length): array
    {
        $start = $this->point($distance);
        $end = $this->point($distance + $length);

        return [$start, $this->along($end->x - $start->x, $end->y - $start->y, $end->z - $start->z, pitched: true)];
    }

    private function frameAt(float $distance): Quaternion
    {
        if ($this->frame === PassingFrame::Fixed) {
            return Quaternion::identity();
        }
        if ($this->wheelbase > 0.0) {
            $back = $this->point($distance - $this->wheelbase / 2.0);
            $front = $this->point($distance + $this->wheelbase / 2.0);
            $x = $front->x - $back->x;
            $y = $front->y - $back->y;
            $z = $front->z - $back->z;
        } else {
            [, $direction] = $this->path->sample(max(0.0, min($this->length, $distance)));
            [$x, $y, $z] = [$direction->x, $direction->y, $direction->z];
        }

        return $this->along($x, $y, $z, $this->frame === PassingFrame::Full);
    }

    /** The rotation that turns +Z along the direction, without roll. */
    private function along(float $x, float $y, float $z, bool $pitched): Quaternion
    {
        $flat = sqrt($x * $x + $z * $z);

        return Quaternion::fromEuler($pitched ? atan2(-$y, $flat) : 0.0, atan2($x, $z), 0.0);
    }
}
