<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\TestCase;
use PHPolygon\Math\Mat4;
use PHPolygon\Rendering\InstanceParams;

/** The 4th per-instance float and the packed velocity: layout without a GPU. */
final class InstanceParamsExtraTest extends TestCase
{
    public function testTheExtraRidesInTheMatrixWAsAMinus(): void
    {
        $m = InstanceParams::withExtra(Mat4::translation(1.0, 2.0, 3.0), 7.0);
        $v = $m->toArray();
        self::assertSame(-7.0, $v[15]);
        self::assertSame([1.0, 2.0, 3.0], [$v[12], $v[13], $v[14]], 'the transform is untouched');

        // Compatible with the three params: they live in m[3], m[7], m[11].
        $both = InstanceParams::withExtra(InstanceParams::matrix(Mat4::identity(), 0.1, 0.2, 0.3), 5.0)->toArray();
        self::assertEqualsWithDelta(0.1, $both[3], 1e-7);
        self::assertEqualsWithDelta(0.3, $both[11], 1e-7);
        self::assertSame(-5.0, $both[15]);
    }

    public function testAFlatBufferTakesTheExtraPerInstance(): void
    {
        $flat = array_merge(Mat4::identity()->toArray(), Mat4::identity()->toArray());
        InstanceParams::writeExtra($flat, 1, 12.0);
        self::assertSame(1.0, $flat[15]);
        self::assertSame(-12.0, $flat[31]);
    }

    public function testANegativeExtraIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        InstanceParams::withExtra(Mat4::identity(), -1.0);
    }

    public function testVelocityPacksIntoAnExactFloat32IntegerAndComesBack(): void
    {
        foreach ([[0.0, 0.0], [1.5, -2.25], [-8.0, 8.0], [8.0, -8.0], [20.0, -20.0], [-8.0, -8.0]] as [$vx, $vz]) {
            $p = InstanceParams::packVelocity($vx, $vz);
            self::assertGreaterThanOrEqual(1.0, $p, 'never 0: that means no 4th float');
            self::assertLessThanOrEqual(InstanceParams::VELOCITY_MAX_PACKED, $p);
            self::assertSame($p, (float) unpack('g', pack('g', $p))[1], 'exact in float32');
            [$x, $z] = InstanceParams::unpackVelocity($p);
            self::assertEqualsWithDelta(max(-8.0, min(8.0, $vx)), $x, 16.0 / 4095.0 / 2.0 + 1e-9, "x of {$vx}");
            self::assertEqualsWithDelta(max(-8.0, min(8.0, $vz)), $z, 16.0 / 4095.0 / 2.0 + 1e-9, "z of {$vz}");
        }
    }

    public function testTheCpuMirrorMovesByVelocityTimesTime(): void
    {
        $m = InstanceParams::withExtra(Mat4::translation(10.0, 1.0, -4.0), InstanceParams::packVelocity(2.0, -1.0));
        $moved = InstanceParams::extrapolated($m, 0.5)->toArray();
        self::assertEqualsWithDelta(11.0, $moved[12], 0.003);
        self::assertSame(1.0, $moved[13]);
        self::assertEqualsWithDelta(-4.5, $moved[14], 0.003);
        self::assertSame(1.0, $moved[15]);

        $plain = Mat4::translation(1.0, 2.0, 3.0);
        self::assertSame($plain, InstanceParams::extrapolated($plain, 0.5), 'no 4th float: unchanged');
        self::assertSame($m, InstanceParams::extrapolated($m, 0.0), 'no time passed: unchanged');
    }
}
