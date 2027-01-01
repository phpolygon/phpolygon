<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Motion;

use InvalidArgumentException;
use PHPolygon\Math\Polyline;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\Motion\PassingFrame;
use PHPolygon\Motion\PassingTrack;
use PHPUnit\Framework\TestCase;

final class PassingTrackTest extends TestCase
{
    public function testAtTheEndOfTheRouteNothingIsMoved(): void
    {
        $track = new PassingTrack($this->rampThenLevel());
        $view = $track->at($track->length());

        $this->assertVec(new Vec3(3.0, 4.0, 5.0), $view->point(new Vec3(3.0, 4.0, 5.0)), 0.0);
        $q = Quaternion::fromEuler(0.1, 0.2, 0.3);
        self::assertSame([$q->x, $q->y, $q->z, $q->w], [$view->turn($q)->x, $view->turn($q)->y, $view->turn($q)->z, $view->turn($q)->w]);
        self::assertSame($track->length(), $track->restAt());
    }

    public function testBeforeTheEndTheSceneryIsAheadByTheDistanceLeft(): void
    {
        $track = new PassingTrack(new Polyline([0.0, 0.0, 0.0, 0.0, 0.0, 100.0]));

        // 40 m still to go: what will stand beside the vehicle is 40 m ahead.
        $this->assertVec(new Vec3(2.0, 0.0, 140.0), $track->at(60.0)->point(new Vec3(2.0, 0.0, 100.0)));
    }

    public function testSlopeIsTravelledWithALevelFloor(): void
    {
        $track = new PassingTrack(new Polyline([0.0, 0.0, 0.0, 0.0, 6.0, 8.0]));
        $view = $track->at(5.0);

        // Half way up: the rest place is 3 m above and 4 m ahead.
        $this->assertVec(new Vec3(0.0, 9.0, 12.0), $view->point(new Vec3(0.0, 6.0, 8.0)));
        $upright = $view->turn(Quaternion::identity());
        self::assertEqualsWithDelta(1.0, abs($upright->w), 1e-9, 'no pitch reaches the scenery');
    }

    public function testRestPlaceCanBeAnywhereOnThePath(): void
    {
        $track = new PassingTrack(new Polyline([0.0, 0.0, 0.0, 0.0, 0.0, 100.0]), restAt: 30.0);

        $this->assertVec(new Vec3(0.0, 0.0, 30.0), $track->at(30.0)->point(new Vec3(0.0, 0.0, 30.0)));
        $this->assertVec(new Vec3(0.0, 0.0, -20.0), $track->at(80.0)->point(new Vec3(0.0, 0.0, 30.0)));
    }

    public function testThePointUnderTheVehicleAlwaysShowsAtTheRestPlace(): void
    {
        $track = new PassingTrack($this->corner(), frame: PassingFrame::Heading, wheelbase: 4.0);

        foreach ([0.0, 3.0, 9.0, 10.0, 11.5, 20.0] as $travelled) {
            $this->assertVec($track->point($track->restAt()), $track->at($travelled)->point($track->point($travelled)));
        }
    }

    public function testFollowingTheHeadingKeepsThePathAheadInFront(): void
    {
        $track = new PassingTrack($this->corner());

        // On the first leg (+Z) of a route that ends travelling along +X: what lies 1 m further on is 1 m
        // "ahead" in the frame of the standing vehicle, which faces +X.
        $view = $track->at(5.0);
        $this->assertVec(new Vec3(11.0, 0.0, 10.0), $view->point(new Vec3(0.0, 0.0, 6.0)));
        $this->assertVec(new Vec3(1.0, 0.0, 0.0), $this->forward($view->turn(Quaternion::identity())));
    }

    public function testFixedFrameOnlySlides(): void
    {
        $track = new PassingTrack($this->corner(), frame: PassingFrame::Fixed);

        $view = $track->at(5.0);
        $this->assertVec(new Vec3(10.0, 0.0, 11.0), $view->point(new Vec3(0.0, 0.0, 6.0)));
        self::assertEqualsWithDelta(1.0, abs($view->turn(Quaternion::identity())->w), 1e-9);
    }

    public function testFullFrameAlsoTakesOutTheSlope(): void
    {
        $track = new PassingTrack(new Polyline([0.0, 0.0, 0.0, 0.0, 6.0, 8.0, 0.0, 6.0, 18.0]), frame: PassingFrame::Full);

        // On the ramp the piece of ramp ahead is straight in front of the vehicle, not above it.
        $view = $track->at(5.0);
        $here = $view->point($track->point(5.0));
        $ahead = $view->point($track->point(6.0));
        $this->assertVec(new Vec3(0.0, 0.0, 1.0), new Vec3($ahead->x - $here->x, $ahead->y - $here->y, $ahead->z - $here->z));
    }

    public function testAWheelbaseTurnsThroughACornerInsteadOfSnapping(): void
    {
        $snapping = new PassingTrack($this->corner());
        $smooth = new PassingTrack($this->corner(), wheelbase: 4.0);

        $angle = fn (PassingTrack $t, float $d): float => atan2(
            $this->forward($t->at($d)->turn(Quaternion::identity()))->x,
            $this->forward($t->at($d)->turn(Quaternion::identity()))->z,
        );

        self::assertEqualsWithDelta(M_PI / 2.0, abs($angle($snapping, 10.01) - $angle($snapping, 9.99)), 1e-6);
        self::assertLessThan(0.02, abs($angle($smooth, 10.01) - $angle($smooth, 9.99)));
        self::assertEqualsWithDelta(M_PI / 4.0, abs($angle($smooth, 10.0)), 1e-6);
    }

    public function testThePathRunsOnStraightBeyondBothEnds(): void
    {
        $track = new PassingTrack($this->corner());

        $this->assertVec(new Vec3(0.0, 0.0, -5.0), $track->point(-5.0));
        $this->assertVec(new Vec3(13.0, 0.0, 10.0), $track->point(23.0));
    }

    public function testAPieceLiesOnTheChordBetweenItsEnds(): void
    {
        $track = new PassingTrack($this->corner());

        [$position, $rotation] = $track->piece(6.0, 8.0);

        $this->assertVec(new Vec3(0.0, 0.0, 6.0), $position);
        $chord = new Vec3(4.0, 0.0, 4.0);
        $this->assertVec($chord->normalize(), $this->forward($rotation));
    }

    public function testAPieceOnASlopePitchesWithIt(): void
    {
        $track = new PassingTrack(new Polyline([0.0, 0.0, 0.0, 0.0, 6.0, 8.0]));

        [, $rotation] = $track->piece(0.0, 5.0);

        $this->assertVec(new Vec3(0.0, 0.6, 0.8), $this->forward($rotation));
    }

    public function testRejectsAPathWithoutLength(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PassingTrack(new Polyline([1.0, 1.0, 1.0]));
    }

    private function rampThenLevel(): Polyline
    {
        return new Polyline([0.0, 0.0, 0.0, 0.0, 6.0, 30.0, 0.0, 6.0, 50.0]);
    }

    /** 10 m along +Z, then 10 m along +X. */
    private function corner(): Polyline
    {
        return new Polyline([0.0, 0.0, 0.0, 0.0, 0.0, 10.0, 10.0, 0.0, 10.0]);
    }

    private function forward(Quaternion $q): Vec3
    {
        return $q->rotateVec3(new Vec3(0.0, 0.0, 1.0));
    }

    private function assertVec(Vec3 $expected, Vec3 $actual, float $delta = 1e-9): void
    {
        self::assertEqualsWithDelta([$expected->x, $expected->y, $expected->z], [$actual->x, $actual->y, $actual->z], $delta);
    }
}
