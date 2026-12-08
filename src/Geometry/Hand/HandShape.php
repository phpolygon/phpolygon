<?php

declare(strict_types=1);

namespace PHPolygon\Geometry\Hand;

use PHPolygon\Geometry\TubeStation;
use PHPolygon\Math\Vec3;

/**
 * The measurements of a hand for {@see HandMesh}: the palm and its two pads as
 * tube cross-sections, the fingers and the thumb as {@see FingerShape} chains.
 * Frame: wrist joint at the origin, fingers toward −Y, palm toward +X, thumb
 * toward +Z – a right hand hanging beside a body that faces +Z. Mirror the mesh
 * in X for the left one.
 *
 * {@see relaxed()} is an adult hand at rest; build your own for gloves, paws,
 * giants or another pose.
 */
final class HandShape
{
    /**
     * @param list<TubeStation> $palm       Wrist to knuckle line (path toward −Y).
     * @param list<TubeStation> $thenar     The ball of the thumb.
     * @param list<TubeStation> $hypothenar The pad along the little-finger edge.
     * @param list<FingerShape> $fingers    Index to little finger.
     * @param FingerShape|null  $thumb      Null = no thumb.
     * @param list<TubeStation> $cuff       Wrist stub reaching UP the arm, see {@see withCuff()}.
     * @param Vec3|null         $cuffUp     Roll of the cuff's sections (null = like the palm, +X).
     */
    public function __construct(
        public readonly array $palm,
        public readonly array $thenar,
        public readonly array $hypothenar,
        public readonly array $fingers,
        public readonly ?FingerShape $thumb,
        public readonly array $cuff = [],
        public readonly ?Vec3 $cuffUp = null,
    ) {
    }

    /**
     * The same hand with a stub of forearm grown into its skin, so it can
     * overlap a separate forearm mesh without a visible step: give the stations
     * the forearm's cross-sections (path from the arm down to the palm), crossing
     * the forearm's surface at a shallow angle. $up turns the sections
     * (`sidePos`/`sideNeg` lie along tangent × up, `up`/`down` along $up) for a
     * forearm that is rolled against the palm.
     *
     * @param list<TubeStation> $cuff
     */
    public function withCuff(array $cuff, ?Vec3 $up = null): self
    {
        return new self($this->palm, $this->thenar, $this->hypothenar, $this->fingers, $this->thumb, $cuff, $up);
    }

    /**
     * An adult hand hanging relaxed: palm slightly cupped, fingers curled more
     * toward the little finger, the thumb forward with its tip beside the index.
     *
     * @param float $length Wrist to middle fingertip (metres); everything scales with it.
     * @param float $girth  Extra factor on all radii (1 = average, > 1 = broader, fleshier).
     * @param float $curl   Factor on all finger flexion (0 = straight, 1 = relaxed).
     */
    public static function relaxed(float $length = 0.185, float $girth = 1.0, float $curl = 1.0): self
    {
        $k = $length / 0.185;
        $r = $k * $girth;
        $v = static fn (float $x, float $y, float $z): Vec3 => new Vec3($x * $k, $y * $k, $z * $k);
        // [x, y, z, thumb-side radius, little-finger-side radius, palm radius, back radius, boxiness]
        $station = static function (array $s) use ($v, $r): TubeStation {
            /** @var array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float, 6: float, 7?: float} $s */
            return new TubeStation($v($s[0], $s[1], $s[2]), $s[3] * $r, $s[4] * $r, $s[5] * $r, $s[6] * $r, $s[7] ?? 0.0);
        };

        // The first sections stay narrow: they sit inside the forearm, and the
        // hand widens only below the wrist, so the joint has one clean edge.
        $palm = array_map($station, [
            [0.000, 0.014, 0.000, 0.021, 0.021, 0.0135, 0.0135],
            [0.000, -0.008, 0.000, 0.0248, 0.0248, 0.0154, 0.0154],
            [-0.001, -0.030, 0.001, 0.036, 0.034, 0.015, 0.015, 0.25],
            [-0.001, -0.058, 0.001, 0.042, 0.039, 0.0120, 0.0126, 0.40],
            [0.000, -0.078, 0.001, 0.042, 0.038, 0.0096, 0.0104, 0.42],
            [0.001, -0.088, 0.000, 0.037, 0.034, 0.0050, 0.0050, 0.30],
        ]);
        $thenar = array_map($station, [
            [0.005, -0.006, 0.012, 0.012, 0.012, 0.009, 0.009],
            [0.007, -0.028, 0.023, 0.017, 0.016, 0.013, 0.011],
            [0.006, -0.050, 0.030, 0.012, 0.012, 0.010, 0.009],
            [0.003, -0.066, 0.031, 0.007, 0.007, 0.006, 0.006],
        ]);
        $hypothenar = array_map($station, [
            [0.004, -0.006, -0.015, 0.011, 0.011, 0.009, 0.009],
            [0.005, -0.032, -0.025, 0.012, 0.012, 0.011, 0.009],
            [0.003, -0.060, -0.027, 0.010, 0.010, 0.009, 0.008],
            [0.001, -0.076, -0.027, 0.007, 0.007, 0.006, 0.007],
        ]);

        return new self(
            $palm,
            $thenar,
            $hypothenar,
            [
                self::finger($k, $r, $curl, 0.0295, -0.087, [0.041, 0.025, 0.022], [0.10, 0.28, 0.22], 0.0101, 0.045),
                self::finger($k, $r, $curl, 0.0095, -0.090, [0.045, 0.029, 0.023], [0.18, 0.34, 0.24], 0.0104, 0.000),
                self::finger($k, $r, $curl, -0.0105, -0.087, [0.042, 0.027, 0.022], [0.24, 0.40, 0.28], 0.0099, -0.040),
                self::finger($k, $r, $curl, -0.0290, -0.081, [0.033, 0.021, 0.020], [0.30, 0.46, 0.30], 0.0087, -0.095),
            ],
            new FingerShape(
                $v(0.003, -0.022, 0.021),
                [0.045 * $k, 0.032 * $k, 0.027 * $k],
                [new Vec3(0.20, -0.74, 0.64), new Vec3(0.27, -0.92, 0.28), new Vec3(0.38, -0.92, 0.06)],
                [0.0128 * $r, 0.0124 * $r, 0.0110 * $r, 0.0090 * $r],
                new Vec3(0.72, 0.0, -0.70),
                0.004 * $k,
            ),
        );
    }

    /**
     * One finger of the preset: measurements are those of the 0.185 m hand and
     * scale with $k (lengths), $r (radii) and $curl (flexion).
     *
     * @param list<float> $lengths
     * @param list<float> $bend
     */
    private static function finger(float $k, float $r, float $curl, float $z, float $y, array $lengths, array $bend, float $radius, float $spread): FingerShape
    {
        $scaled = [];
        foreach ($lengths as $length) {
            $scaled[] = $length * $k;
        }
        $flexed = [];
        foreach ($bend as $angle) {
            $flexed[] = $angle * $curl;
        }

        return FingerShape::curled(
            new Vec3(0.001 * $k, $y * $k, $z * $k),
            $scaled,
            $flexed,
            [$radius * $r * 1.04, $radius * $r * 0.98, $radius * $r * 0.88, $radius * $r * 0.75],
            $spread,
            0.012 * $k,
        );
    }
}
