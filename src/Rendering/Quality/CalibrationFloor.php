<?php

declare(strict_types=1);

namespace PHPolygon\Rendering\Quality;

/**
 * The lowest profile the first-launch calibration / recalibrate button may pick (EngineConfig::$calibrationFloor).
 * The tier search steps down only along settings that stay at or above it, so a slow or loaded machine ends on the
 * floor instead of on a picture the game never wants to show (e.g. unlit shading, a heavily upscaled render scale).
 * It limits the AUTOMATIC choice only: the player's own picks in the options panel are never clamped.
 *
 * No floor (null in the config, or {@see none()}) = the full stack, as before.
 */
final readonly class CalibrationFloor
{
    /** False = the search never switches ShaderQuality to Lite. */
    public bool $allowLite;

    public function __construct(
        /** Lowest render scale the search may pick (0 = no limit; the stack's levels are 1.0 ... 0.5 in 0.1 steps). */
        public float $minRenderScale = 0.0,
        /** False = the search never switches ShaderQuality to Unlit. */
        public bool $allowUnlit = true,
        /**
         * Whether the search may switch to the Lite tier. null (default) follows $allowUnlit: a floor
         * that rules out the reduced lighting of Unlit keeps the full one.
         */
        ?bool $allowLite = null,
    ) {
        $this->allowLite = $allowLite ?? $allowUnlit;
    }

    public static function none(): self
    {
        return new self();
    }

    /** Whether $level (a render scale the stack offers) is above the floor. */
    public function allowsRenderScale(float $level): bool
    {
        return $level + 1e-9 >= $this->minRenderScale;
    }
}
