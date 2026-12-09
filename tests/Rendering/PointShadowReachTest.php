<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\TestCase;
use PHPolygon\Math\Mat4;
use PHPolygon\Rendering\Shadow\PointShadowReach;

/**
 * Which instances of a batch sign a point light's cube: the ones in reach, mesh radius
 * and scale included, and nothing else.
 */
final class PointShadowReachTest extends TestCase
{
    private static function packed(Mat4 ...$matrices): string
    {
        $bytes = '';
        foreach ($matrices as $m) {
            $bytes .= pack('f*', ...$m->toArray());
        }

        return $bytes;
    }

    private static function tokenOf(PointShadowReach $reach, string $bytes, float $meshRadius = 1.0, float $radius = 10.0, float $sway = 0.0): string
    {
        $key = $reach->batch($bytes, intdiv(strlen($bytes), 64), $meshRadius);
        self::assertNotNull($key);

        return $reach->token($key, 0.0, 0.0, 0.0, $radius, $sway);
    }

    public function testAnInstanceOutOfReachDoesNotChangeTheToken(): void
    {
        $reach = new PointShadowReach();
        $near = Mat4::translation(3.0, 0.0, 0.0);

        $before = self::tokenOf($reach, self::packed($near, Mat4::translation(50.0, 0.0, 0.0)));
        $after = self::tokenOf($reach, self::packed($near, Mat4::translation(60.0, 0.0, 0.0)));

        self::assertNotSame('', $before);
        self::assertSame($before, $after);
    }

    public function testAMovingInstanceInReachChangesTheToken(): void
    {
        $reach = new PointShadowReach();

        self::assertNotSame(
            self::tokenOf($reach, self::packed(Mat4::translation(3.0, 0.0, 0.0))),
            self::tokenOf($reach, self::packed(Mat4::translation(3.0, 0.1, 0.0))),
        );
    }

    public function testNothingInReachGivesAnEmptyToken(): void
    {
        // Two instances on opposite sides: a sphere around the whole batch would contain the light.
        $bytes = self::packed(Mat4::translation(-40.0, 0.0, 0.0), Mat4::translation(40.0, 0.0, 0.0));

        self::assertSame('', self::tokenOf(new PointShadowReach(), $bytes));
    }

    public function testMeshRadiusAndScaleCount(): void
    {
        $reach = new PointShadowReach();
        $at = Mat4::translation(15.0, 0.0, 0.0);

        self::assertSame('', self::tokenOf($reach, self::packed($at), meshRadius: 4.0));
        self::assertNotSame('', self::tokenOf($reach, self::packed($at), meshRadius: 6.0));
        $scaled = $at->multiply(Mat4::scaling(1.0, 6.0, 1.0));
        self::assertNotSame('', self::tokenOf($reach, self::packed($scaled), meshRadius: 1.0));
    }

    public function testSwayWidensTheReach(): void
    {
        $reach = new PointShadowReach();
        $bytes = self::packed(Mat4::translation(24.4, 0.0, 0.0));

        self::assertSame('', self::tokenOf($reach, $bytes, meshRadius: 14.0));
        self::assertNotSame('', self::tokenOf($reach, $bytes, meshRadius: 14.0, sway: 1.0));
    }

    public function testUnusableBatchesAreLeftToTheCaller(): void
    {
        $reach = new PointShadowReach();
        $one = self::packed(Mat4::identity());

        self::assertNull($reach->batch($one, 1, null), 'unknown mesh');
        self::assertNull($reach->batch($one, 2, 1.0), 'fewer bytes than instances');
        self::assertNull($reach->batch('', 0, 1.0));
        $many = str_repeat($one, PointShadowReach::MAX_INSTANCES + 1);
        self::assertNull($reach->batch($many, PointShadowReach::MAX_INSTANCES + 1, 1.0));
    }

    public function testAPackedVelocityIsReported(): void
    {
        $reach = new PointShadowReach();
        $m = Mat4::identity()->toArray();
        $still = $reach->batch(pack('f*', ...$m), 1, 1.0);
        $m[15] = -5.0;
        $moving = $reach->batch(pack('f*', ...$m), 1, 1.0);

        self::assertNotNull($still);
        self::assertNotNull($moving);
        self::assertFalse($reach->movesBetweenTicks($still));
        self::assertTrue($reach->movesBetweenTicks($moving));
    }

    public function testContentThatStopsComingIsForgotten(): void
    {
        $reach = new PointShadowReach();
        $reach->beginFrame();
        $key = $reach->batch(self::packed(Mat4::identity()), 1, 1.0);
        self::assertNotNull($key);
        $reach->beginFrame();
        self::assertNotSame('', $reach->token($key, 0.0, 0.0, 0.0, 5.0), 'kept for one frame');
        $reach->beginFrame();

        self::assertSame('', $reach->token($key, 0.0, 0.0, 0.0, 5.0));
    }
}
