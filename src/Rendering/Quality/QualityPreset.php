<?php

declare(strict_types=1);

namespace PHPolygon\Rendering\Quality;

use PHPolygon\Rendering\GraphicsSettings;

/**
 * A one-click "graphics: low / medium / high" over {@see GraphicsSettings}, for
 * menus that do not want to expose every knob.
 *
 * A preset sets quality tiers only: shadows, ambient occlusion, screen-space
 * reflections, surface relief, anti-aliasing, anisotropy, cloud shadows and
 * bloom. Everything else (resolution and upscaling, frame pacing, display, look,
 * accessibility, GPU, quality mode, game effects) stays the player's. Medium is
 * the engine's defaults for those fields. The tiers are a design choice, not the
 * result of a measurement; {@see GraphicsAutoTuner} is the measured route.
 */
enum QualityPreset: string
{
    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';

    public function applyTo(GraphicsSettings $settings): GraphicsSettings
    {
        return match ($this) {
            self::Low => $settings->with(
                shadowQuality: ShadowQuality::Low,
                ambientOcclusion: ScreenSpaceAO::Off,
                ssr: ScreenSpaceReflections::Off,
                surfaceRelief: SurfaceRelief::Cavity,
                antiAliasing: AntiAliasing::Fxaa,
                anisotropy: 2,
                cloudShadows: false,
                bloom: false,
            ),
            self::Medium => $settings->with(
                shadowQuality: ShadowQuality::Medium,
                ambientOcclusion: ScreenSpaceAO::Medium,
                ssr: ScreenSpaceReflections::Off,
                surfaceRelief: SurfaceRelief::Parallax,
                antiAliasing: AntiAliasing::Fxaa,
                anisotropy: 4,
                cloudShadows: true,
                bloom: true,
            ),
            self::High => $settings->with(
                shadowQuality: ShadowQuality::High,
                ambientOcclusion: ScreenSpaceAO::High,
                ssr: ScreenSpaceReflections::High,
                surfaceRelief: SurfaceRelief::Parallax,
                // Falls back to FXAA on renderers without a temporal pass (AntiAliasing::fallback()).
                antiAliasing: AntiAliasing::Taa,
                anisotropy: 16,
                cloudShadows: true,
                bloom: true,
            ),
        };
    }

    /** The preset these settings correspond to, or null when the player mixed their own ("custom"). */
    public static function matching(GraphicsSettings $settings): ?self
    {
        foreach (self::cases() as $preset) {
            if ($preset->applyTo($settings)->toJson() === $settings->toJson()) {
                return $preset;
            }
        }

        return null;
    }

    public function label(): string
    {
        return match ($this) {
            self::Low => 'Low',
            self::Medium => 'Medium',
            self::High => 'High',
        };
    }
}
