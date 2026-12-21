<?php

declare(strict_types=1);

namespace PHPolygon\UI\Menu;

use PHPolygon\Rendering\Renderer2DInterface;

/**
 * What a menu draws below its panel: a title picture, a scene, a slow animation. {@see MenuRenderer::draw()} calls it
 * first, so the dimming, the panel and the footer land on top. {@see ParallaxBackdrop} is a ready-made layered one;
 * a game implements the interface for anything else (a 3D render target blitted as a texture, a still image).
 *
 * Motion rules the implementation has to honour: at most 2 Hz of change, no full-screen flicker, and with
 * `$reducedMotion` it shows its still end frame (the same picture for every `$time`).
 */
interface MenuBackdrop
{
    /**
     * @param float $time seconds since the menu opened ({@see MenuBackdropClock::time()}; 0 under reduced motion)
     * @param bool $reducedMotion the player asked for less motion: draw the still frame, ignore $time
     */
    public function draw(Renderer2DInterface $renderer, float $time, bool $reducedMotion): void;
}
