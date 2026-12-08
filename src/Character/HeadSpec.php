<?php

declare(strict_types=1);

namespace PHPolygon\Character;

/**
 * The head shape (an ellipse on top, a softened jaw below, squashed in Z) and
 * the peaked cap that fits it. The defaults are a neutral, near-lifelike head;
 * a game with a stylised look passes its own.
 */
final readonly class HeadSpec
{
    /**
     * @param list<list<float>> $capRings Crown of the cap, top to bottom:
     *        [y, half-width, front radius, back radius, z-centre] in the head frame.
     * @param array{0: float, 1: float, 2: float} $capVisorRadii Semi-axes of the visor.
     */
    public function __construct(
        public float $height = 0.25,
        public float $width = 0.21,
        /** Depth as a fraction of the width. */
        public float $depth = 0.92,
        /** How much the jaw narrows below the centre (0 = a plain ellipse). */
        public float $jawSoftening = 0.14,
        /** Head centre above the shoulder joint plane; the chin should dip over the neck top. */
        public float $centerAboveShoulder = 0.27,
        public int $profileSteps = 14,
        public int $segments = 20,
        public array $capRings = [
            [0.160, 0.117, 0.112, 0.116, -0.0035],
            [0.134, 0.122, 0.117, 0.121, -0.0035],
            [0.090, 0.122, 0.115, 0.120, -0.005],
            [0.055, 0.117, 0.110, 0.117, -0.007],
        ],
        public int $capSegments = 24,
        public float $capTopBulge = 0.006,
        public array $capVisorRadii = [0.092, 0.009, 0.061],
        public float $capVisorTilt = 0.22,
        public float $capVisorY = 0.060,
        public float $capVisorZ = 0.110,
    ) {}

    /** Radius of the (round, pre-squash) head at height $y above its centre. */
    public function radiusAt(float $y): float
    {
        $hh = $this->height / 2.0;
        $t = max(-1.0, min(1.0, $y / $hh));
        $r = $this->width / 2.0 * sqrt(max(0.0, 1.0 - $t * $t));

        return $t < 0.0 ? $r * (1.0 - $this->jawSoftening * $t * $t) : $r;
    }
}
