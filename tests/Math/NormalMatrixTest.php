<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Math;

use PHPUnit\Framework\TestCase;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\NormalMatrix;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;

/**
 * The normal matrix of a single draw computed for its nine entries only must be the same
 * bits as the one taken from the whole inverse Mat4 (the pixels depend on those bits).
 */
final class NormalMatrixTest extends TestCase
{
    private static function bytes(array $floats): string
    {
        return pack('e*', ...$floats);
    }

    private static function assertSameBits(Mat4 $m): void
    {
        self::assertSame(
            self::bytes(NormalMatrix::viaInverse($m)),
            self::bytes(NormalMatrix::fromFloats($m->toArray())),
        );
    }

    /** @return float a value in [-$range, $range] from a seeded generator */
    private static function rnd(int &$seed, float $range): float
    {
        $seed = ($seed * 1103515245 + 12345) & 0x7fffffff;

        return (($seed / 0x7fffffff) * 2.0 - 1.0) * $range;
    }

    public function testIdentityAndTranslation(): void
    {
        self::assertSameBits(Mat4::identity());
        self::assertSameBits(Mat4::translation(3.5, -2.0, 11.25));
    }

    public function testRandomAffineMatricesWithNonUniformScale(): void
    {
        $seed = 20261209;
        for ($i = 0; $i < 500; $i++) {
            $q = Quaternion::fromEuler(self::rnd($seed, 3.1), self::rnd($seed, 3.1), self::rnd($seed, 3.1));
            $m = Mat4::trs(
                new Vec3(self::rnd($seed, 100.0), self::rnd($seed, 100.0), self::rnd($seed, 100.0)),
                $q,
                new Vec3(0.05 + abs(self::rnd($seed, 8.0)), 0.05 + abs(self::rnd($seed, 8.0)), 0.05 + abs(self::rnd($seed, 8.0))),
            );
            self::assertSameBits($m);
        }
    }

    public function testRandomGeneralMatricesWithABottomRowThatIsNotAffine(): void
    {
        $seed = 77;
        for ($i = 0; $i < 300; $i++) {
            $f = [];
            for ($k = 0; $k < 16; $k++) {
                $f[] = self::rnd($seed, 5.0);
            }
            self::assertSameBits(new Mat4($f));
        }
    }

    public function testNearSingularAndSingularMatricesTakeTheSameFallback(): void
    {
        // Determinant below 1e-10: Mat4::inverse() answers the identity.
        self::assertSameBits(Mat4::scaling(0.0, 1.0, 1.0));
        self::assertSameBits(Mat4::scaling(1.0e-4, 1.0e-4, 1.0e-4));
        self::assertSameBits(Mat4::scaling(1.0e-3, 1.0e-3, 1.0e-3));
        self::assertSame([1.0, 0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 1.0], NormalMatrix::fromFloats(Mat4::scaling(0.0, 2.0, 2.0)->toArray()));
        // Just above the threshold on one side, just below on the other.
        foreach ([1.0e-3, 2.0e-3, 4.64e-4, 4.65e-4, 4.7e-4] as $s) {
            self::assertSameBits(Mat4::scaling($s, $s, $s));
        }
    }

    public function testNonFiniteEntriesGiveTheSameBits(): void
    {
        $f = Mat4::identity()->toArray();
        $f[12] = INF;
        self::assertSameBits(new Mat4($f));
        $f = Mat4::identity()->toArray();
        $f[0] = NAN;
        self::assertSameBits(new Mat4($f));
    }
}
