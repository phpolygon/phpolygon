<?php

declare(strict_types=1);

namespace PHPolygon\UI\Menu;

/**
 * One layer of a {@see ParallaxBackdrop}: a draw callback and how it moves. Distances are logical pixels, speeds
 * pixels per second, the sway is a slow sine. All motion stops under reduced motion.
 */
final class BackdropLayer
{
    /** Slowest sway period allowed to stay under 2 Hz of change. */
    public const MIN_SWAY_PERIOD = 0.5;

    /**
     * @param \Closure(\PHPolygon\Rendering\Renderer2DInterface, float, float, float, float): void $draw
     *        receives the renderer, the screen width and height and the layer's current offset (dx, dy); draw your
     *        picture shifted by the offset
     * @param float $depth 0 = far away (hardly follows the pointer), 1 = near; scales {@see ParallaxBackdrop::$pointerRange}
     * @param float $driftX constant drift in px/s
     * @param float $driftY constant drift in px/s
     * @param float $wrapX when > 0 the drift loops after this many px and the callback is drawn one period before
     *        and after as well, so a picture as wide as the period tiles seamlessly
     * @param float $wrapY the same vertically
     * @param float $swayX amplitude of the slow sine around the drift position, px
     * @param float $swayY amplitude of the slow sine, px
     * @param float $swayPeriod seconds per sway cycle, at least {@see MIN_SWAY_PERIOD}
     */
    public function __construct(
        public readonly \Closure $draw,
        public readonly float $depth = 0.0,
        public readonly float $driftX = 0.0,
        public readonly float $driftY = 0.0,
        public readonly float $wrapX = 0.0,
        public readonly float $wrapY = 0.0,
        public readonly float $swayX = 0.0,
        public readonly float $swayY = 0.0,
        public readonly float $swayPeriod = 8.0,
    ) {}

    /**
     * Offset at $time without the pointer part.
     *
     * @return array{float, float}
     */
    public function offsetAt(float $time): array
    {
        $dx = $this->driftX * $time;
        $dy = $this->driftY * $time;
        if ($this->wrapX > 0.0) {
            $dx = fmod($dx, $this->wrapX);
        }
        if ($this->wrapY > 0.0) {
            $dy = fmod($dy, $this->wrapY);
        }
        $phase = 2.0 * M_PI * $time / max(self::MIN_SWAY_PERIOD, $this->swayPeriod);

        return [$dx + $this->swayX * sin($phase), $dy + $this->swayY * sin($phase)];
    }
}
