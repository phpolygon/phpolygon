<?php

declare(strict_types=1);

namespace PHPolygon\Character;

/**
 * Cross-section tables of the sculpted body parts (the defaults are a clothed
 * adult: shirt torso, trouser seat and legs, short sleeves, bare forearms).
 *
 * Rings run top to bottom. A symmetric ring is [y, half-width (X), front radius
 * (+Z), back radius (-Z), z-centre]; a sided ring (right side of the figure,
 * +X = inner) is [y, +X radius, -X radius, front, back, x-centre, z-centre].
 */
final readonly class BodyProfiles
{
    /**
     * @param list<list<float>> $torso    Collar, shoulder slope, chest, waist and a hem over the waistband.
     * @param list<list<float>> $pelvis   Waistband, hips, seat and a narrow crotch.
     * @param list<list<float>> $neck     A short column running up behind the chin.
     * @param list<list<float>> $upperArm Shoulder, biceps and triceps, a hem at the elbow.
     * @param list<list<float>> $forearm  Muscle swell below the elbow, flat wrist running into the hand's cuff.
     * @param list<list<float>> $deltoid  Sided: from the trapezius over the joint into the sleeve.
     * @param list<list<float>> $thigh    Sided: full at the hip, tapering to the knee.
     * @param list<list<float>> $calf     Sided: calf swell behind, hem over the shoe.
     * @param list<array{0: float, 1: float, 2: float}> $handCuff Wrist grown into the hand's skin:
     *        [height above the wrist joint, half-width (X), half-depth (Z)].
     */
    public function __construct(
        public array $torso = [
            [0.384, 0.063, 0.058, 0.068, -0.004],
            [0.366, 0.090, 0.068, 0.079, -0.004],
            [0.342, 0.142, 0.080, 0.088, -0.004],
            [0.312, 0.196, 0.091, 0.095, -0.004],
            [0.280, 0.221, 0.102, 0.101, -0.002],
            [0.244, 0.218, 0.115, 0.106, 0.000],
            [0.196, 0.190, 0.124, 0.108, 0.000],
            [0.140, 0.174, 0.126, 0.108, 0.000],
            [0.060, 0.164, 0.114, 0.101, 0.000],
            [-0.015, 0.153, 0.103, 0.093, 0.000],
            [-0.085, 0.153, 0.101, 0.095, 0.000],
            [-0.145, 0.160, 0.107, 0.107, 0.000],
            [-0.190, 0.166, 0.111, 0.116, 0.000],
        ],
        public array $pelvis = [
            [0.150, 0.144, 0.096, 0.100, 0.000],
            [0.110, 0.163, 0.106, 0.113, 0.000],
            [0.068, 0.181, 0.105, 0.125, -0.002],
            [0.030, 0.173, 0.097, 0.124, -0.004],
            [0.000, 0.133, 0.081, 0.104, -0.004],
            [-0.022, 0.073, 0.060, 0.073, -0.004],
        ],
        public array $neck = [
            [0.110, 0.052, 0.040, 0.052, -0.014],
            [0.070, 0.058, 0.050, 0.058, -0.006],
            [0.040, 0.060, 0.056, 0.062, 0.000],
            [0.012, 0.063, 0.057, 0.066, -0.002],
            [-0.020, 0.076, 0.054, 0.076, -0.006],
            [-0.045, 0.092, 0.052, 0.080, -0.008],
        ],
        public array $upperArm = [
            [-0.012, 0.022, 0.024, 0.024, 0.000],
            [-0.032, 0.043, 0.045, 0.045, 0.000],
            [-0.060, 0.053, 0.054, 0.054, 0.000],
            [-0.125, 0.048, 0.054, 0.051, 0.000],
            [-0.210, 0.043, 0.046, 0.047, 0.000],
            [-0.268, 0.043, 0.043, 0.045, 0.000],
            [-0.292, 0.046, 0.046, 0.048, 0.000],
        ],
        public array $forearm = [
            [0.000, 0.037, 0.037, 0.038, 0.000],
            [-0.040, 0.042, 0.044, 0.042, 0.000],
            [-0.090, 0.040, 0.042, 0.039, 0.000],
            [-0.160, 0.0305, 0.0345, 0.0330, 0.000],
            [-0.205, 0.0248, 0.0290, 0.0285, 0.000],
            [-0.232, 0.0222, 0.0262, 0.0262, 0.000],
            [-0.247, 0.0200, 0.0236, 0.0236, 0.000],
            [-0.262, 0.0140, 0.0168, 0.0168, 0.000],
        ],
        public array $deltoid = [
            [0.016, 0.030, 0.038, 0.030, 0.030, 0.024, 0.000],
            [-0.002, 0.048, 0.050, 0.046, 0.046, 0.018, 0.000],
            [-0.022, 0.056, 0.057, 0.055, 0.055, 0.009, 0.000],
            [-0.046, 0.054, 0.056, 0.0575, 0.0575, 0.002, 0.000],
            [-0.068, 0.047, 0.050, 0.0505, 0.0505, 0.000, 0.000],
            [-0.092, 0.038, 0.041, 0.042, 0.042, 0.000, 0.000],
        ],
        public array $thigh = [
            [0.000, 0.088, 0.085, 0.096, 0.100, 0.000, 0.000],
            [-0.070, 0.090, 0.092, 0.098, 0.097, 0.000, 0.000],
            [-0.170, 0.082, 0.085, 0.090, 0.084, 0.000, 0.002],
            [-0.270, 0.072, 0.073, 0.078, 0.072, 0.000, 0.002],
            [-0.350, 0.064, 0.065, 0.069, 0.063, 0.000, 0.000],
            [-0.395, 0.065, 0.065, 0.069, 0.065, 0.000, 0.001],
            [-0.420, 0.065, 0.065, 0.069, 0.065, 0.000, 0.000],
        ],
        public array $calf = [
            [0.000, 0.065, 0.065, 0.069, 0.065, 0.000, 0.000],
            [-0.050, 0.065, 0.065, 0.069, 0.065, 0.000, 0.000],
            [-0.130, 0.070, 0.068, 0.065, 0.081, 0.000, 0.000],
            [-0.220, 0.062, 0.061, 0.062, 0.069, 0.000, 0.000],
            [-0.310, 0.059, 0.059, 0.062, 0.060, 0.000, 0.000],
            [-0.352, 0.061, 0.061, 0.066, 0.061, 0.000, 0.000],
            [-0.385, 0.062, 0.062, 0.068, 0.063, 0.000, 0.000],
        ],
        public array $handCuff = [
            [0.046, 0.0233, 0.0274],
            [0.028, 0.0223, 0.0263],
            [0.012, 0.0214, 0.0253],
            [-0.008, 0.0180, 0.0250],
        ],
        /** Wrist to middle fingertip of the hand preset, and its thickness factor. */
        public float $handLength = 0.183,
        public float $handThickness = 1.04,
        /** Triangle budget of one hand's skin (the nails come on top). */
        public int $handTriangles = 1750,
        /** How far the relaxed palm turns from "facing the body" toward the back (radians). */
        public float $handPronation = 0.30,
    ) {}

    /** How much thinner the bare skin lies than the garment tables above (a few percent of ease). */
    private const float NUDE_EASE = 0.96;

    /**
     * The same body without garments: every table of $base (default: the clothed
     * adult above) with the cloth taken off. Ring heights and centres stay, so the
     * sockets and joints do not move; radii shrink by a few percent of garment
     * ease, the shirt hem flare and the trouser hem over the shoe fall away (the
     * waist and the ankle taper), and no radius is larger than in $base. Clothes of
     * another module sized for the clothed tables fit over this body.
     */
    public static function nude(?self $base = null): self
    {
        $b = $base ?? new self();
        $k = self::NUDE_EASE;

        return new self(
            torso: self::eased($b->torso, $k, [11 => 0.93, 12 => 0.90]),
            pelvis: self::eased($b->pelvis, $k),
            neck: $b->neck,
            upperArm: self::eased($b->upperArm, $k, [6 => 0.92]),
            forearm: $b->forearm,
            deltoid: self::eased($b->deltoid, $k),
            thigh: self::eased($b->thigh, $k),
            calf: self::eased($b->calf, $k, [5 => 0.74, 6 => 0.62]),
            handCuff: $b->handCuff,
            handLength: $b->handLength,
            handThickness: $b->handThickness,
            handTriangles: $b->handTriangles,
            handPronation: $b->handPronation,
        );
    }

    /**
     * @param list<list<float>> $rings
     * @param array<int, float> $perRing factor of single rings, instead of $k
     * @return list<list<float>>
     */
    private static function eased(array $rings, float $k, array $perRing = []): array
    {
        $out = [];
        foreach ($rings as $i => $ring) {
            $f = min($k, $perRing[$i] ?? $k);
            // Symmetric ring [y, half-width, front, back, z-centre]: radii 1..3; sided [y, +X, -X, front, back, x, z]: radii 1..4.
            $last = count($ring) >= 7 ? 4 : 3;
            foreach ($ring as $j => $v) {
                if ($j >= 1 && $j <= $last) {
                    $ring[$j] = $v * $f;
                }
            }
            $out[] = $ring;
        }

        return $out;
    }
}
