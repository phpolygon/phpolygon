<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Camera;

use InvalidArgumentException;
use PHPolygon\Camera\CameraEasing;
use PHPolygon\Camera\CameraFlight;
use PHPolygon\Camera\CameraFlightChain;
use PHPolygon\Math\Vec3;
use PHPUnit\Framework\TestCase;

final class CameraFlightChainTest extends TestCase
{
    private function flight(float $x0, float $x1): CameraFlight
    {
        return new CameraFlight([new Vec3($x0, 10, 0), new Vec3($x1, 10, 0)], new Vec3(($x0 + $x1) / 2, 0, -50), 1.0, CameraEasing::Linear);
    }

    public function testSegmentsPlayInOrderWithOwnDurations(): void
    {
        $c = new CameraFlightChain([
            ['flight' => $this->flight(0, 10), 'seconds' => 2.0],
            ['flight' => $this->flight(100, 130), 'seconds' => 6.0],
        ]);
        self::assertEqualsWithDelta(8.0, $c->totalDuration(), 1e-9);
        self::assertSame(0, $c->segmentAt(1.9));
        self::assertSame(1, $c->segmentAt(2.0));
        self::assertEqualsWithDelta(5.0, $c->poseAt(1.0)->position->x, 1e-6);
        self::assertEqualsWithDelta(100.0, $c->poseAt(2.0)->position->x, 1e-6);
        self::assertEqualsWithDelta(115.0, $c->poseAt(5.0)->position->x, 1e-6);
        self::assertEqualsWithDelta(130.0, $c->poseAt(99.0)->position->x, 1e-6, 'clamps at the end');
    }

    public function testBlendGlidesFromPreviousEndPose(): void
    {
        $c = new CameraFlightChain([
            ['flight' => $this->flight(0, 10), 'seconds' => 1.0],
            ['flight' => $this->flight(100, 110), 'seconds' => 2.0, 'blendIn' => 1.0],
        ]);
        self::assertEqualsWithDelta(10.0, $c->poseAt(1.0)->position->x, 1e-6);
        $mid = $c->poseAt(1.5)->position->x;
        self::assertGreaterThan(10.0, $mid);
        self::assertLessThan(105.0, $mid);
        self::assertEqualsWithDelta(105.0, $c->poseAt(2.0)->position->x, 1e-6);
    }

    public function testRejectsBadSeconds(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new CameraFlightChain([['flight' => $this->flight(0, 10), 'seconds' => 0.0]]);
    }

    public function testRejectsBlendLongerThanSegment(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new CameraFlightChain([
            ['flight' => $this->flight(0, 10), 'seconds' => 1.0],
            ['flight' => $this->flight(5, 6), 'seconds' => 1.0, 'blendIn' => 2.0],
        ]);
    }
}
