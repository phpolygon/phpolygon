<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Geo;

use InvalidArgumentException;
use PHPolygon\Geo\EquirectangularProjection;
use PHPolygon\Geo\LambertConformalConicProjection;
use PHPUnit\Framework\TestCase;

final class ProjectionTest extends TestCase
{
    private const RADIUS = 6371000.0;

    public function testEquirectangularIsLinearInBothAngles(): void
    {
        $p = new EquirectangularProjection();

        self::assertEqualsWithDelta([0.0, 0.0], $p->project(0.0, 0.0), 1e-9);
        self::assertEqualsWithDelta([self::RADIUS * M_PI, self::RADIUS * M_PI / 2], $p->project(180.0, 90.0), 1e-6);
    }

    public function testEquirectangularWrapsAroundItsCentralMeridian(): void
    {
        $p = new EquirectangularProjection(centralLongitude: 170.0);

        self::assertEqualsWithDelta(self::RADIUS * deg2rad(20.0), $p->project(-170.0, 0.0)[0], 1e-6);
    }

    public function testLambertPutsItsOriginAtZeroAndKeepsTheStandardParallelTrue(): void
    {
        $p = new LambertConformalConicProjection(10.0, 50.0, 45.0, 55.0);

        self::assertEqualsWithDelta([0.0, 0.0], $p->project(10.0, 50.0), 1e-6);
        $a = $p->project(10.0, 45.0);
        $b = $p->project(11.0, 45.0);
        self::assertEqualsWithDelta(self::RADIUS * cos(deg2rad(45.0)) * deg2rad(1.0), hypot($b[0] - $a[0], $b[1] - $a[1]), 5.0);
        self::assertGreaterThan(0.0, $p->project(10.0, 55.0)[1]);
        self::assertGreaterThan(0.0, $p->project(20.0, 50.0)[0]);
    }

    public function testLambertDistanceBetweenTwoCitiesIsCloseToTheGreatCircle(): void
    {
        $p = new LambertConformalConicProjection(10.0, 50.0, 45.0, 55.0);
        $berlin = $p->project(13.399603, 52.523764);
        $paris = $p->project(2.352992, 48.858092);

        self::assertEqualsWithDelta(878_000.0, hypot($berlin[0] - $paris[0], $berlin[1] - $paris[1]), 9_000.0);
    }

    public function testBothProjectionsCanBeReversed(): void
    {
        $projections = [
            new EquirectangularProjection(11.0, 40.0),
            new LambertConformalConicProjection(10.0, 50.0, 45.0, 55.0),
            new LambertConformalConicProjection(-20.0, -35.0, -30.0, -50.0),
            new LambertConformalConicProjection(0.0, 45.0, 45.0, 45.0),
        ];
        foreach ($projections as $projection) {
            foreach ([[13.4, 52.5], [-20.0, -40.0], [2.35, 48.86]] as [$lon, $lat]) {
                [$x, $y] = $projection->project($lon, $lat);
                self::assertEqualsWithDelta([$lon, $lat], $projection->unproject($x, $y), 1e-7, $projection::class);
            }
        }
    }

    public function testLambertStaysFiniteAtThePoles(): void
    {
        $p = new LambertConformalConicProjection(10.0, 50.0, 45.0, 55.0);

        foreach ([90.0, -90.0] as $lat) {
            foreach ($p->project(0.0, $lat) as $value) {
                self::assertTrue(is_finite($value));
            }
        }
    }

    public function testLambertRefusesParallelsThatMakeNoCone(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new LambertConformalConicProjection(0.0, 0.0, 30.0, -30.0);
    }
}
