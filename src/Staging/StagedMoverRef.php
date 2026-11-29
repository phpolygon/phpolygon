<?php

declare(strict_types=1);

namespace PHPolygon\Staging;

use PHPolygon\Component\StagedMover;
use PHPolygon\Component\Transform3D;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;

/**
 * One staged mover with its resolved path: rest pose, end pose and the timed points between them.
 * Pure arithmetic on the clock handed in.
 *
 * @internal to {@see \PHPolygon\System\StagedSceneSystem}
 */
final class StagedMoverRef
{
    public readonly Vec3 $rest;
    public readonly Vec3 $end;
    public readonly Quaternion $restRotation;
    public readonly Quaternion $endRotation;
    /** When the mover stands at its end, in seconds on the demonstration's clock. */
    public readonly float $arrival;

    /** @var list<array{float, Vec3}> time and position, from the start of the travel to the arrival */
    private readonly array $keys;
    /** @var list<float> way along the path up to each key (m) */
    private readonly array $way;

    public function __construct(
        public readonly int $entityId,
        public readonly StagedMover $mover,
        public readonly Transform3D $transform,
    ) {
        // Captured on the component, so a rebuilt index never takes a written pose for the authored one.
        $mover->authoredPosition ??= clone $transform->position;
        $mover->authoredRotation ??= clone $transform->rotation;

        $this->rest = $mover->rest ?? $mover->authoredPosition;
        $this->end = $mover->end ?? $this->rest;
        $this->restRotation = $mover->restRotation ?? $mover->authoredRotation;
        $this->endRotation = $mover->endRotation ?? $this->restRotation;

        $points = [];
        foreach ($mover->waypoints as $point) {
            if (count($point) === 4) {
                $points[] = [max($mover->delay, (float) $point[0]), new Vec3((float) $point[1], (float) $point[2], (float) $point[3])];
            }
        }
        usort($points, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        $arrival = $mover->delay + $mover->duration;
        if ($points !== []) {
            $arrival = max($arrival, $points[count($points) - 1][0]);
        }
        $this->arrival = $arrival;
        $this->keys = [[$mover->delay, $this->rest], ...$points, [$arrival, $this->end]];

        $way = [0.0];
        for ($i = 1, $n = count($this->keys); $i < $n; $i++) {
            $way[] = $way[$i - 1] + $this->keys[$i][1]->sub($this->keys[$i - 1][1])->length();
        }
        $this->way = $way;
    }

    public function demonstrationPosition(float $time): Vec3
    {
        if ($time >= $this->arrival) {
            return $this->end;
        }
        if ($time <= $this->mover->delay) {
            return $this->rest;
        }
        for ($i = 1, $n = count($this->keys); $i < $n; $i++) {
            [$to, $position] = $this->keys[$i];
            if ($time < $to) {
                [$from, $previous] = $this->keys[$i - 1];

                return $previous->lerp($position, ($time - $from) / ($to - $from));
            }
        }

        return $this->end;
    }

    public function demonstrationRotation(float $time): Quaternion
    {
        $span = $this->arrival - $this->mover->delay;
        if ($span <= 0.0) {
            return $time >= $this->arrival ? $this->endRotation : $this->restRotation;
        }

        return $this->rotationAt(max(0.0, min(1.0, ($time - $this->mover->delay) / $span)));
    }

    /** Length of the declared quiet repeat: back, pause, forward. 0 = nothing to repeat. */
    public function repeatDuration(): float
    {
        $drive = $this->repeatDrive();

        return $drive > 0.0 ? 2.0 * $drive + $this->mover->repeatPause : 0.0;
    }

    /** Share of the way (0 = rest, 1 = end) at $time seconds of the quiet repeat. */
    public function repeatFraction(float $time): float
    {
        $drive = $this->repeatDrive();
        if ($drive <= 0.0) {
            return 1.0;
        }
        if ($time < $drive) {
            return 1.0 - $time / $drive;
        }

        return min(1.0, max(0.0, $time - $drive - $this->mover->repeatPause) / $drive);
    }

    /** The place after $fraction of the way along the path. */
    public function positionAlong(float $fraction): Vec3
    {
        $last = count($this->keys) - 1;
        $total = $this->way[$last];
        if ($fraction >= 1.0 || $total <= 0.0) {
            return $this->end;
        }
        $at = max(0.0, $fraction) * $total;
        for ($i = 1; $i <= $last; $i++) {
            if ($at < $this->way[$i]) {
                return $this->keys[$i - 1][1]->lerp(
                    $this->keys[$i][1],
                    ($at - $this->way[$i - 1]) / ($this->way[$i] - $this->way[$i - 1]),
                );
            }
        }

        return $this->end;
    }

    public function rotationAt(float $fraction): Quaternion
    {
        if ($fraction <= 0.0 || $this->restRotation === $this->endRotation) {
            return $this->restRotation;
        }

        return $fraction >= 1.0 ? $this->endRotation : $this->restRotation->slerp($this->endRotation, $fraction);
    }

    private function repeatDrive(): float
    {
        return $this->mover->repeatSeconds > 0.0 ? $this->mover->repeatSeconds : $this->mover->duration;
    }
}
