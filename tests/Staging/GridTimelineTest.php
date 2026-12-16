<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Staging;

use PHPolygon\Component\StagedMover;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\Staging\Grid\GridMove;
use PHPolygon\Staging\Grid\GridPose;
use PHPolygon\Staging\Grid\GridRunDriver;
use PHPolygon\Staging\Grid\GridTimeline;
use PHPolygon\Staging\StagedPhase;
use PHPolygon\Staging\StagedPose;
use PHPUnit\Framework\TestCase;

final class GridTimelineTest extends TestCase
{
    /** Start at (0, 2) facing north, two steps north to the wall, turn right, two steps east to the goal. */
    private static function toTheGoal(float $maxRun = 10.0): GridTimeline
    {
        return GridTimeline::fromStates([
            [0, 2, 0],
            [0, 1, 0, 'forward'],
            [0, 0, 0, 'forward'],
            [0, 0, 1, 'turn_right'],
            [1, 0, 1, 'forward'],
            [2, 0, 1, 'forward'],
        ], maxRun: $maxRun);
    }

    public function testARunToTheWallATurnAndTheGoal(): void
    {
        $run = self::toTheGoal();
        self::assertCount(5, $run->moves);
        self::assertEqualsWithDelta(0.5 + 4 * 0.55 + 0.35 + 0.6, $run->duration, 1e-9);

        $start = $run->pose(0.2);
        self::assertSame([0.0, 2.0, 0.0, -1], [$start->x, $start->z, $start->yaw, $start->index]);
        $turning = $run->pose($run->startOf(2) + 0.5 * $run->lengthOf(2));
        self::assertSame('turn_right', $turning->action);
        self::assertEqualsWithDelta(-M_PI_4, $turning->yaw, 1e-9, 'a right turn is negative');
        self::assertEqualsWithDelta(0.0, $turning->z, 1e-9);
        self::assertTrue($turning->moving());
        $end = $run->finalPose();
        self::assertSame([2.0, 0.0], [$end->x, $end->z]);
        self::assertEqualsWithDelta(-M_PI_2, $end->yaw, 1e-9);
        self::assertFalse($end->moving());
    }

    public function testThePoseIsContinuous(): void
    {
        $run = self::toTheGoal();
        $last = $run->pose(0.0);
        for ($t = 0.0; $t <= $run->duration + 0.5; $t += 0.01) {
            $pose = $run->pose($t);
            self::assertLessThan(0.05, abs($pose->x - $last->x) + abs($pose->z - $last->z), "cell at $t");
            self::assertLessThan(0.1, abs($pose->yaw - $last->yaw), "yaw at $t");
            $last = $pose;
        }
    }

    public function testLongRunsArePlayedFaster(): void
    {
        $run = self::toTheGoal(maxRun: 1.0);
        self::assertEqualsWithDelta(0.5 + 1.0 + 0.6, $run->duration, 1e-9);
        self::assertSame(2.0, $run->finalPose()->x);
    }

    public function testMovesThatDoNothingAreSkippedUnlessTheirActionTakesTime(): void
    {
        $moves = [new GridMove(0, 0, 0, 0, action: 'grab'), new GridMove(0, 0, 1, 0, action: 'forward')];
        self::assertCount(1, (new GridTimeline($moves))->moves);
        $gripping = new GridTimeline($moves, actionSeconds: ['grab' => 0.9]);
        self::assertCount(2, $gripping->moves);
        $mid = $gripping->pose(0.5 + 0.45);
        self::assertSame(['grab', 0.5], [$mid->action, round($mid->progress, 6)], 'the game dips and hands over from tag and progress');
        $own = new GridTimeline([new GridMove(0, 0, 0, 0, action: 'x', seconds: 2.0)], lead: 0.0, tail: 0.0);
        self::assertSame(2.0, $own->duration);
    }

    public function testAHalfTurnGoesRightAndALeftTurnIsPositive(): void
    {
        $moves = GridTimeline::movesFromStates([[0, 0, 0], [0, 0, 3, 'left'], [0, 0, 1, 'back']]);
        self::assertEqualsWithDelta(M_PI_2, $moves[0]->yawTo, 1e-9);
        self::assertEqualsWithDelta(M_PI_2 - M_PI, $moves[1]->yawTo, 1e-9);
    }

    public function testTheDriverMovesAGroupOfPartsAndTurnsItTogether(): void
    {
        $run = self::toTheGoal();
        $driver = new GridRunDriver(fn (string $key): ?GridTimeline => $key === 'bot' ? $run : null, new Vec3(1.0, 0.0, 0.0), new Vec3(0.0, 0.0, 1.0));
        $body = new StagedMover('bot', rest: new Vec3(10.0, 0.0, 10.0));
        $arm = new StagedMover('bot', rest: new Vec3(12.0, 0.0, 10.0));
        $driver->bind([], [1 => $body, 2 => $arm]);

        self::assertEqualsWithDelta($run->duration, $driver->duration('bot'), 1e-9);
        self::assertNull($driver->duration('other'));
        self::assertNull($this->pose($driver, $body, StagedPhase::Rest, 0.0));

        $settledBody = $this->pose($driver, $body, StagedPhase::Settled, 0.0);
        $settledArm = $this->pose($driver, $arm, StagedPhase::Settled, 0.0);
        // Two cells east, two north (-z); turned right about the middle (11, 0, 10): the body lies north of it, the arm south.
        self::assertEqualsWithDelta(13.0, $settledBody->position->x, 1e-9);
        self::assertEqualsWithDelta(7.0, $settledBody->position->z, 1e-9);
        self::assertEqualsWithDelta(13.0, $settledArm->position->x, 1e-9);
        self::assertEqualsWithDelta(9.0, $settledArm->position->z, 1e-9);
        self::assertSame(
            [$settledBody->position->x, $settledBody->position->z],
            [$this->pose($driver, $body, StagedPhase::Demonstrating, $run->duration)->position->x, $this->pose($driver, $body, StagedPhase::Demonstrating, $run->duration)->position->z],
            'the demonstration ends where the settled state is',
        );
    }

    public function testAHopComesFromTheGameAndARunningKeyReturnsAndReplays(): void
    {
        $run = self::toTheGoal();
        $lift = static fn (GridPose $p): float => $p->action === 'forward' && $p->moving() ? sin(M_PI * $p->progress) : 0.0;
        $driver = new GridRunDriver(fn (string $key): GridTimeline => $run, new Vec3(1.0, 0.0, 0.0), new Vec3(0.0, 0.0, 1.0), returnSeconds: 2.0, lift: $lift);
        $body = new StagedMover('bot', rest: Vec3::zero());
        $driver->bind([], [1 => $body]);
        self::assertTrue($driver->runs('bot'));

        $hop = $this->pose($driver, $body, StagedPhase::Demonstrating, $run->startOf(0) + 0.5 * $run->lengthOf(0));
        self::assertEqualsWithDelta(1.0, $hop->position->y, 1e-9);

        $atEnd = $this->pose($driver, $body, StagedPhase::Running, 0.0);
        self::assertEqualsWithDelta(2.0, $atEnd->position->x, 1e-9, 'running starts where the demonstration ended');
        $half = $this->pose($driver, $body, StagedPhase::Running, 1.0);
        self::assertEqualsWithDelta(1.0, $half->position->x, 1e-9);
        self::assertEqualsWithDelta(-1.0, $half->position->z, 1e-9);
        $again = $this->pose($driver, $body, StagedPhase::Running, 2.0 + 0.2);
        self::assertEqualsWithDelta(0.0, $again->position->x, 1e-9, 'back at the start, the run begins anew');
        self::assertEqualsWithDelta(0.0, $again->position->z, 1e-9);
    }

    private function pose(GridRunDriver $driver, StagedMover $mover, StagedPhase $phase, float $time): ?StagedPose
    {
        return $driver->pose(1, $mover, $mover->rest ?? Vec3::zero(), Quaternion::identity(), $phase, $time);
    }
}
