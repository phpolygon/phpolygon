<?php

declare(strict_types=1);

namespace PHPolygon\Staging\Grid;

use PHPolygon\Component\StagedMover;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\Staging\StagedDriver;
use PHPolygon\Staging\StagedPhase;
use PHPolygon\Staging\StagedPose;

/**
 * Drives the movers of a machine along a {@see GridTimeline}. Each mover's rest is its place at the start cell; a cell further
 * is `$stepX` per column and `$stepZ` per row in the mover's local space. Turning turns all of a driver's movers about the middle
 * of their rest positions, so a machine of several parts stays together. The key's timeline comes from a closure asked every
 * update (cache there what is expensive: a new program under a settled key shows at once); null = as declared.
 *
 * With `$returnSeconds` > 0 the key keeps running once settled: the machine eases back to the start, then replays the run.
 * `$lift` adds a height from the pose (a hop, a dip). A game that carries a part or does more subclasses {@see offset()}.
 * Writes nothing: the staged scene system stays the only writer.
 */
class GridRunDriver extends StagedDriver
{
    /** Action tag of the way back while running. */
    public const string RETURN_ACTION = 'return';

    /** @var array<string, Vec3> key => middle of its movers' rest positions */
    private array $pivots = [];

    /**
     * @param \Closure(string): ?GridTimeline $timeline key => the run it replays
     * @param (\Closure(GridPose): float)|null $lift     height above the cell plane
     */
    public function __construct(
        private readonly \Closure $timeline,
        private readonly Vec3 $stepX,
        private readonly Vec3 $stepZ,
        private readonly float $returnSeconds = 0.0,
        private readonly ?\Closure $lift = null,
    ) {
    }

    public function bind(array $parts, array $movers): void
    {
        $sums = [];
        $counts = [];
        foreach ($movers as $mover) {
            $rest = $mover->rest ?? $mover->authoredPosition ?? Vec3::zero();
            $sums[$mover->key] = isset($sums[$mover->key]) ? $sums[$mover->key]->add($rest) : $rest;
            $counts[$mover->key] = ($counts[$mover->key] ?? 0) + 1;
        }
        $this->pivots = [];
        foreach ($sums as $key => $sum) {
            $this->pivots[$key] = $sum->mul(1.0 / $counts[$key]);
        }
    }

    public function runs(string $key): bool
    {
        return $this->returnSeconds > 0.0 && ($this->timeline)($key) !== null;
    }

    public function duration(string $key): ?float
    {
        return ($this->timeline)($key)?->duration;
    }

    public function pose(
        int $entityId,
        StagedMover $mover,
        Vec3 $rest,
        Quaternion $restRotation,
        StagedPhase $phase,
        float $time,
    ): ?StagedPose {
        $run = ($this->timeline)($mover->key);
        if ($phase === StagedPhase::Rest || $run === null) {
            return null;
        }
        $grid = match ($phase) {
            StagedPhase::Demonstrating, StagedPhase::Repeating => $run->pose($time),
            StagedPhase::Running => $this->running($run, $time),
            StagedPhase::Settled => $run->finalPose(),
        };
        $turn = Quaternion::fromAxisAngle(new Vec3(0.0, 1.0, 0.0), $grid->yaw);

        return new StagedPose(
            $rest->add($this->offset($mover, $run, $grid, $rest)),
            $turn->multiply($restRotation),
        );
    }

    /** Where the mover is relative to its rest: the way driven, the turn about the pivot and the lift. */
    protected function offset(StagedMover $mover, GridTimeline $run, GridPose $pose, Vec3 $rest): Vec3
    {
        $way = $this->stepX->mul($pose->x - $run->startX)->add($this->stepZ->mul($pose->z - $run->startZ));
        $arm = $rest->sub($this->pivots[$mover->key] ?? $rest);
        $turned = Quaternion::fromAxisAngle(new Vec3(0.0, 1.0, 0.0), $pose->yaw)->rotateVec3($arm)->sub($arm);
        $height = $this->lift !== null ? ($this->lift)($pose) : 0.0;

        return $way->add($turned)->add(new Vec3(0.0, $height, 0.0));
    }

    /** The clock starts where the demonstration ended: with the way back. */
    private function running(GridTimeline $run, float $time): GridPose
    {
        $at = fmod($time + $run->duration, $run->duration + $this->returnSeconds);
        if ($at < $run->duration) {
            return $run->pose($at);
        }
        $u = min(1.0, ($at - $run->duration) / $this->returnSeconds);
        $back = 1.0 - $u * $u * (3.0 - 2.0 * $u);
        $last = $run->finalPose();

        return new GridPose(
            $run->startX + ($last->x - $run->startX) * $back,
            $run->startZ + ($last->z - $run->startZ) * $back,
            $last->yaw * $back,
            self::RETURN_ACTION,
            $u,
            $last->index,
        );
    }
}
