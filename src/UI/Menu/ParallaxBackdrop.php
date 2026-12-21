<?php

declare(strict_types=1);

namespace PHPolygon\UI\Menu;

use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Renderer2DInterface;

/**
 * Reference {@see MenuBackdrop}: a stack of {@see BackdropLayer}s, far to near, each drifting slowly and optionally
 * shifting with the pointer (parallax). The game supplies what each layer draws; the engine supplies the motion.
 *
 * ```php
 * $backdrop = (new ParallaxBackdrop(Color::rgba(10, 12, 20)))
 *     ->addLayer(new BackdropLayer($drawSky, depth: 0.1, driftX: 6.0, wrapX: 1600.0))
 *     ->addLayer(new BackdropLayer($drawMidground, depth: 0.5))
 *     ->addLayer(new BackdropLayer($drawForeground, depth: 1.0, swayY: 2.0, swayPeriod: 9.0));
 * $clock->advance($dt);
 * MenuRenderer::draw($renderer, $menu, $style, backdrop: $backdrop, clock: $clock);
 * ```
 *
 * Under reduced motion every layer sits at its rest position (time 0, pointer ignored): the same picture whatever
 * time it is handed.
 */
final class ParallaxBackdrop implements MenuBackdrop
{
    /** Pixels a layer with depth 1 shifts when the pointer is at the edge of the screen. */
    public float $pointerRange = 24.0;

    /** @var list<BackdropLayer> far to near */
    private array $layers = [];

    private float $pointerX = 0.0;
    private float $pointerY = 0.0;

    public function __construct(private readonly ?Color $background = null) {}

    public function addLayer(BackdropLayer $layer): self
    {
        $this->layers[] = $layer;

        return $this;
    }

    /** @return list<BackdropLayer> */
    public function layers(): array
    {
        return $this->layers;
    }

    /** Pointer position as -1..1 from the screen centre (x right, y down); the parallax follows it. */
    public function setPointer(float $x, float $y): void
    {
        $this->pointerX = max(-1.0, min(1.0, $x));
        $this->pointerY = max(-1.0, min(1.0, $y));
    }

    /** Convenience for {@see setPointer()}: pixel coordinates of the pointer on a screen of this size. */
    public function setPointerPixels(float $x, float $y, float $screenWidth, float $screenHeight): void
    {
        $this->setPointer(
            $screenWidth > 0.0 ? ($x / $screenWidth) * 2.0 - 1.0 : 0.0,
            $screenHeight > 0.0 ? ($y / $screenHeight) * 2.0 - 1.0 : 0.0,
        );
    }

    public function draw(Renderer2DInterface $renderer, float $time, bool $reducedMotion): void
    {
        $w = (float) $renderer->getWidth();
        $h = (float) $renderer->getHeight();
        $t = $reducedMotion ? 0.0 : $time;
        if ($this->background !== null) {
            $renderer->drawRect(0.0, 0.0, $w, $h, $this->background);
        }
        foreach ($this->layers as $layer) {
            [$dx, $dy] = $layer->offsetAt($t);
            if (!$reducedMotion) {
                $dx += $this->pointerX * $this->pointerRange * $layer->depth;
                $dy += $this->pointerY * $this->pointerRange * $layer->depth;
            }
            // A looping layer is drawn one period before and after as well (the drift may run either way and
            // the pointer shifts it), so the seam never shows.
            $xs = $layer->wrapX > 0.0 ? [$dx - $layer->wrapX, $dx, $dx + $layer->wrapX] : [$dx];
            $ys = $layer->wrapY > 0.0 ? [$dy - $layer->wrapY, $dy, $dy + $layer->wrapY] : [$dy];
            foreach ($xs as $x) {
                foreach ($ys as $y) {
                    ($layer->draw)($renderer, $w, $h, $x, $y);
                }
            }
        }
    }
}
