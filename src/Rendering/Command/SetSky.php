<?php

declare(strict_types=1);

namespace PHPolygon\Rendering\Command;

use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Color;

/**
 * Set atmospheric sky parameters for the current frame. The renderer draws
 * the sky as a fullscreen pass whose fragment shader reconstructs a world-
 * space view ray from the camera and evaluates the atmospheric model from
 * these parameters per pixel — no skybox geometry is involved.
 *
 * The sun disc and glow are baked into the fragment; a separate 3D Sun
 * entity (if any) is drawn as regular opaque geometry on top.
 */
final class SetSky
{
    public function __construct(
        /** Direction FROM surface TOWARD the sun (normalized). */
        public readonly Vec3 $sunDirection,
        public readonly Color $sunColor,
        public readonly float $sunIntensity,
        public readonly Color $zenithColor,
        public readonly Color $horizonColor,
        public readonly Color $groundColor,
        /** Angular radius of the sun disc in radians (≈ 0.004 for real sun). */
        public readonly float $sunSize = 0.02,
        /** Angular extent of the sun glow halo in radians. */
        public readonly float $sunGlowSize = 0.2,
        public readonly float $sunGlowIntensity = 0.3,
        /** Moon direction FROM surface TOWARD the moon. Null = no moon drawn. */
        public readonly ?Vec3 $moonDirection = null,
        public readonly Color $moonColor = new Color(0.85, 0.87, 0.95),
        public readonly float $moonIntensity = 0.0,
        /** 0..1, fraction of sky filled with cloud cover. */
        public readonly float $cloudCover = 0.0,
        /** Cloud layer altitude (world units above the camera). */
        public readonly float $cloudAltitude = 45.0,
        /** 0..1 — contrast / opacity of clouds (low humidity = wispy). */
        public readonly float $cloudDensity = 0.7,
        /** Horizontal drift speed of the cloud noise (world units / sec). */
        public readonly float $cloudWindSpeed = 1.5,
        /** Wind direction in the XZ plane (normalized in-shader). */
        public readonly Vec3 $cloudWindDirection = new Vec3(1.0, 0.0, 0.2),
        /** 0..1 — horizon haze density (more = thicker, lower visibility). */
        public readonly float $fogDensity = 0.0,
        /** 0..1 — storm darkening: 0 = white fair-weather cumulus, 1 = dark
         *  rain/thunder/snow clouds. Driven by the Weather precipitation state. */
        public readonly float $cloudDarkness = 0.0,
        /** 0..1 — brightness of the starfield. 0 = no stars. */
        public readonly float $starBrightness = 0.0,
        /** Game-world time accumulator for cloud drift animation. */
        public readonly float $time = 0.0,
        /**
         * Distance (world units) the cloud field has drifted along
         * $cloudWindDirection. The producer integrates speed × dt, so a change
         * of $cloudWindSpeed only changes how fast the field moves from now on.
         * Null = legacy fallback $time × $cloudWindSpeed, which is only correct
         * for a constant wind speed: with a varying speed the product jumps by
         * $time × Δspeed and the clouds race faster the longer the game runs.
         */
        public readonly ?float $cloudOffset = null,
        /** Lightning flash 0..1: the clouds glow from within towards the strike and a bolt reaches down. */
        public readonly float $lightning = 0.0,
        /** Direction of the strike about +Y (radians, 0 = +Z). */
        public readonly float $lightningAzimuth = 0.0,
        /** Moon phase 0..1 (0 new, 0.5 full): the lit part of the disc. */
        public readonly float $moonPhase = 0.5,
        /** High fog layer 0..1: a grey stratus veil that flattens the sky. */
        public readonly float $highFog = 0.0,
        /**
         * Cloud-to-cloud lightning (shader plan 10.2): the flash stays inside the cloud
         * layer - no bolt reaches down, the clouds light up from within around it.
         */
        public readonly bool $lightningInCloud = false,
        /** Distance of the flash from the camera in metres (the volume light inside the clouds). */
        public readonly float $lightningDistance = 350.0,
        /**
         * Aurora 0..1 (shader plan, deferred item): green curtains with violet tops that
         * fold and drift across the night sky; visible where the sky is dark.
         */
        public readonly float $aurora = 0.0,
        /**
         * Physical sky 0..1 (shader plan 4.3): weight of a single-scattering atmosphere
         * (Rayleigh + Mie over a planet) against the authored zenith/horizon gradient. It
         * derives the blue day sky, the pale horizon and the reddening at sunset from the
         * sun alone; once the sun sinks below about -7 degrees the authored gradient takes
         * over again, so the night keeps its designed colours.
         */
        public readonly float $physicalSky = 0.0,
        /**
         * City / horizon glow: light of a lit settlement (or any ground source) scattered into the low sky, a band
         * that is strongest at the horizon and fades upwards, independent of the sun. Colour and intensity are
         * display-referred like the gradient colours and are ADDED to the sky (intensity 0 = off, the previous
         * look, with the shader branch skipped). Use it for the night glow of a city instead of tinting
         * $horizonColor, which also colours the sun-lit day sky and the below-horizon blend.
         */
        public readonly Color $cityGlowColor = new Color(1.0, 0.55, 0.25),
        public readonly float $cityGlowIntensity = 0.0,
        /**
         * Extent of the glow band as the sine of the elevation (the e-folding height): 0.25 reaches about 15 degrees
         * up before it falls to 37 %, 0.1 hugs the horizon.
         */
        public readonly float $cityGlowHeight = 0.25,
        /**
         * Shape of the stars; the defaults are the look without them. Any other value draws round point stars (placed
         * anew, not the default field thinned out). $starSize scales the radius of a point (0.1 .. 1; 1 =
         * 0.0015 rad as a Gaussian with a gain of 1.8), never thinner than about a pixel and dimmed instead.
         */
        public readonly float $starSize = 1.0,
        /** Share of the default number of stars (0 = none, 1 = default, up to 4). */
        public readonly float $starDensity = 1.0,
        /** 0..1 - unequal brightness: 0 spreads it evenly, 1 gives many faint stars and few bright ones. */
        public readonly float $starVariation = 0.0,
    ) {}

    /** Cloud drift distance the renderer applies (see $cloudOffset). */
    public function cloudDrift(): float
    {
        return $this->cloudOffset ?? $this->time * $this->cloudWindSpeed;
    }
}
