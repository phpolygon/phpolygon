<?php

declare(strict_types=1);

namespace PHPolygon\Rendering\Quality;

use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\Quality\ScreenSpaceReflections;

/**
 * Cost-impact-ordered tier stack used by both the GraphicsAutoTuner and
 * the AdaptiveQualityController. downgrade() returns the next-cheaper
 * variant of $current; upgrade() returns the next-richer variant. Both
 * return null when no further step is available.
 *
 * Order (most-expensive-per-pixel first so adaptation buys the largest
 * frame-time recovery for the smallest perceptual change):
 *   1. VolumetricFog   on -> off (8-sample raymarch per fragment)
 *   2. SSR             High -> Low -> Off (24-step world-space raymarch)
 *      SurfaceRelief   Parallax -> Cavity (up to 12 height lookups per fragment)
 *   3. RenderScale     1.0 -> 0.5 in 0.1 increments
 *   4. ScreenSpaceAO   High -> Medium -> Low -> Off (curvature ALU)
 *   5. ShadowQuality   High -> Medium -> Low -> Off
 *   6. ViewDistance    200 -> 150 -> 100 -> 75
 *   7. AntiAliasing    MSAA4x -> MSAA2x -> FXAA -> Off
 *   8. CloudShadows    on -> off
 *   9. Bloom           on -> off
 *  10. Vignette        > 0 -> 0 (cheap effect, last among in-shader items)
 *      SurfaceRelief   Cavity -> Off (one height lookup, but visible)
 *  11. ShaderQuality   Full -> Lite -> Unlit (last because it is highly visible)
 *  12. Anisotropy      16 -> 8 -> 4 -> 2 -> 1
 *
 * A game places its own effects with {@see registerStep()} at an {@see AdaptiveSlot}
 * between these steps; with none registered the stack is exactly this list.
 *
 * TextureQuality, MeshLodTier and ColorGradingPreset are deliberately
 * excluded - the first two have hot-swap cost (texture re-upload, mesh
 * regeneration) that far outweighs any one frame's saving; ColorGrading
 * is a stylistic choice, not a perf knob.
 */
final class AdaptiveTierStack
{
    /** @return list<float> */
    private const RENDER_SCALE_LEVELS = [1.0, 0.9, 0.8, 0.7, 0.6, 0.5];
    /** @return list<float> */
    private const VIEW_DISTANCE_LEVELS = [200.0, 150.0, 100.0, 75.0];
    /** @return list<int> */
    private const ANISOTROPY_LEVELS = [16, 8, 4, 2, 1];

    /**
     * Whether the active renderer can apply a shading rate (VIO_FEATURE_SHADING_RATE).
     * Off until the engine confirms it from the renderer probe: the stack then skips
     * the shading-rate steps, so a downgrade never lands on a setting that changes
     * nothing, and behaves exactly as before the feature existed.
     */
    private static bool $shadingRateAvailable = false;

    /** @var array<string, AdaptiveStep> */
    private static array $steps = [];

    public static function registerStep(AdaptiveStep $step): void
    {
        self::$steps[$step->name] = $step;
    }

    public static function clearSteps(): void
    {
        self::$steps = [];
    }

    /** One registered effect of $slot switched off, or null when all of them are. */
    private static function stepDown(GraphicsSettings $current, AdaptiveSlot $slot): ?GraphicsSettings
    {
        foreach (self::$steps as $step) {
            if ($step->slot === $slot && $current->effectEnabled($step->name, $step->default)) {
                return $current->with(effects: [$step->name => false]);
            }
        }
        return null;
    }

    /** The reverse of {@see stepDown()}: the effect switched off last comes back first. */
    private static function stepUp(GraphicsSettings $current, AdaptiveSlot $slot): ?GraphicsSettings
    {
        foreach (array_reverse(self::$steps) as $step) {
            if ($step->slot === $slot && !$current->effectEnabled($step->name, $step->default)) {
                return $current->with(effects: [$step->name => true]);
            }
        }
        return null;
    }

    public static function setShadingRateAvailable(bool $available): void
    {
        self::$shadingRateAvailable = $available;
    }

    public static function shadingRateAvailable(): bool
    {
        return self::$shadingRateAvailable;
    }

    /**
     * The next cheaper variant of $current, or null at the bottom. With a $floor the steps that would cross it
     * (a render scale below its minimum, Unlit shading when not allowed) are skipped, and the search goes on
     * with the next cost item, so the result is the cheapest profile that still respects the floor.
     */
    public static function downgrade(GraphicsSettings $current, ?CalibrationFloor $floor = null): ?GraphicsSettings
    {
        $step = self::stepDown($current, AdaptiveSlot::First);
        if ($step !== null) {
            return $step;
        }

        // 1. VolumetricFog (8-step raymarch is the most expensive per-fragment cost in the stack)
        if ($current->volumetricFog) {
            return $current->with(volumetricFog: false);
        }

        // 2. SSR (24-step world-space raymarch + composite pass)
        $ssrNext = match ($current->ssr) {
            ScreenSpaceReflections::High => ScreenSpaceReflections::Low,
            ScreenSpaceReflections::Low  => ScreenSpaceReflections::Off,
            ScreenSpaceReflections::Off  => null,
        };
        if ($ssrNext !== null) {
            return $current->with(ssr: $ssrNext);
        }

        // 2b. Parallax relief (a height-field march per fragment on relief materials)
        if ($current->surfaceRelief === SurfaceRelief::Parallax) {
            return $current->with(surfaceRelief: SurfaceRelief::Cavity);
        }

        $step = self::stepDown($current, AdaptiveSlot::AfterReflections);
        if ($step !== null) {
            return $step;
        }

        // 3. Shading rate 2x2: a quarter of the fragment work at full geometry and
        // UI resolution, no upscaling blur - cheaper than the first render-scale step.
        if (self::$shadingRateAvailable && $current->shadingRate === ShadingRate::Full) {
            return $current->with(shadingRate: ShadingRate::Half);
        }

        // 4. RenderScale
        $idx = self::indexFloat(self::RENDER_SCALE_LEVELS, $current->renderScale);
        if ($idx !== null && $idx + 1 < count(self::RENDER_SCALE_LEVELS)
            && ($floor === null || $floor->allowsRenderScale(self::RENDER_SCALE_LEVELS[$idx + 1]))) {
            return $current->with(renderScale: self::RENDER_SCALE_LEVELS[$idx + 1]);
        }

        $step = self::stepDown($current, AdaptiveSlot::AfterRenderScale);
        if ($step !== null) {
            return $step;
        }

        // 5. Shading rate 4x4, once the render scale has bottomed out.
        if (self::$shadingRateAvailable && $current->shadingRate === ShadingRate::Half) {
            return $current->with(shadingRate: ShadingRate::Quarter);
        }

        // 6. ScreenSpaceAO
        $aoNext = match ($current->ambientOcclusion) {
            ScreenSpaceAO::High => ScreenSpaceAO::Medium,
            ScreenSpaceAO::Medium => ScreenSpaceAO::Low,
            ScreenSpaceAO::Low => ScreenSpaceAO::Off,
            ScreenSpaceAO::Off => null,
        };
        if ($aoNext !== null) {
            return $current->with(ambientOcclusion: $aoNext);
        }

        // 4. ShadowQuality
        $next = match ($current->shadowQuality) {
            ShadowQuality::High => ShadowQuality::Medium,
            ShadowQuality::Medium => ShadowQuality::Low,
            ShadowQuality::Low => ShadowQuality::Off,
            ShadowQuality::Off => null,
        };
        if ($next !== null) {
            return $current->with(shadowQuality: $next);
        }

        $step = self::stepDown($current, AdaptiveSlot::AfterShadows);
        if ($step !== null) {
            return $step;
        }

        // 5. ViewDistance
        $idx = self::indexFloat(self::VIEW_DISTANCE_LEVELS, $current->viewDistance);
        if ($idx !== null && $idx + 1 < count(self::VIEW_DISTANCE_LEVELS)) {
            return $current->with(viewDistance: self::VIEW_DISTANCE_LEVELS[$idx + 1]);
        }

        // 6. AntiAliasing
        $aaNext = match ($current->antiAliasing) {
            AntiAliasing::Msaa4x => AntiAliasing::Msaa2x,
            AntiAliasing::Msaa2x => AntiAliasing::Fxaa,
            AntiAliasing::Fxaa => AntiAliasing::Off,
            AntiAliasing::Taa  => AntiAliasing::Fxaa,
            AntiAliasing::Off => null,
        };
        if ($aaNext !== null) {
            return $current->with(antiAliasing: $aaNext);
        }

        // 7. CloudShadows
        if ($current->cloudShadows) {
            return $current->with(cloudShadows: false);
        }

        // 8. Bloom
        if ($current->bloom) {
            return $current->with(bloom: false);
        }

        $step = self::stepDown($current, AdaptiveSlot::AfterBloom);
        if ($step !== null) {
            return $step;
        }

        // 9. Vignette (cheap, but visible - dropped after the heavy hitters)
        if ($current->vignetteIntensity > 0.0) {
            return $current->with(vignetteIntensity: 0.0);
        }

        // 9b. Cavity relief (one height lookup, but visible)
        if ($current->surfaceRelief === SurfaceRelief::Cavity) {
            return $current->with(surfaceRelief: SurfaceRelief::Off);
        }

        $step = self::stepDown($current, AdaptiveSlot::BeforeUnlit);
        if ($step !== null) {
            return $step;
        }

        // 10. ShaderQuality
        // Full -> Lite -> Unlit, as far as the floor allows; without Lite, Full goes to Unlit at once.
        $lite = $floor === null || $floor->allowLite;
        if ($current->shaderQuality === ShaderQuality::Full && $lite) {
            return $current->with(shaderQuality: ShaderQuality::Lite);
        }
        if ($current->shaderQuality !== ShaderQuality::Unlit && ($floor === null || $floor->allowUnlit)) {
            return $current->with(shaderQuality: ShaderQuality::Unlit);
        }

        // 11. Anisotropy
        $idx = self::indexInt(self::ANISOTROPY_LEVELS, $current->anisotropy);
        if ($idx !== null && $idx + 1 < count(self::ANISOTROPY_LEVELS)) {
            return $current->with(anisotropy: self::ANISOTROPY_LEVELS[$idx + 1]);
        }

        return null;
    }

    /** @param ShaderQuality $maxShaderQuality tiers above it are skipped (GraphicsSettingsManager::maxShaderQuality()) */
    public static function upgrade(GraphicsSettings $current, ShaderQuality $maxShaderQuality = ShaderQuality::Full): ?GraphicsSettings
    {
        // Walk the same stack in reverse, picking the most-recently-degraded
        // setting first.
        $idx = self::indexInt(self::ANISOTROPY_LEVELS, $current->anisotropy);
        if ($idx !== null && $idx > 0) {
            return $current->with(anisotropy: self::ANISOTROPY_LEVELS[$idx - 1]);
        }

        if ($current->shaderQuality === ShaderQuality::Unlit && $maxShaderQuality !== ShaderQuality::Unlit) {
            return $current->with(shaderQuality: ShaderQuality::Lite);
        }
        if ($current->shaderQuality === ShaderQuality::Lite && $maxShaderQuality === ShaderQuality::Full) {
            return $current->with(shaderQuality: ShaderQuality::Full);
        }

        $step = self::stepUp($current, AdaptiveSlot::BeforeUnlit);
        if ($step !== null) {
            return $step;
        }

        if ($current->surfaceRelief === SurfaceRelief::Off) {
            return $current->with(surfaceRelief: SurfaceRelief::Cavity);
        }

        // Vignette is intentionally not auto-restored: the player may have
        // set it to 0 explicitly, and there is no original-value memory in
        // GraphicsSettings to honour. Games that want the controller to
        // raise the vignette back should call $manager->update() with the
        // preferred value when they detect the upgrade signal.

        $step = self::stepUp($current, AdaptiveSlot::AfterBloom);
        if ($step !== null) {
            return $step;
        }

        if (!$current->bloom) {
            return $current->with(bloom: true);
        }

        if (!$current->cloudShadows) {
            return $current->with(cloudShadows: true);
        }

        $aaNext = match ($current->antiAliasing) {
            AntiAliasing::Off => AntiAliasing::Fxaa,
            AntiAliasing::Fxaa => AntiAliasing::Msaa2x,
            AntiAliasing::Msaa2x => AntiAliasing::Msaa4x,
            AntiAliasing::Msaa4x, AntiAliasing::Taa => null,
        };
        if ($aaNext !== null) {
            return $current->with(antiAliasing: $aaNext);
        }

        $idx = self::indexFloat(self::VIEW_DISTANCE_LEVELS, $current->viewDistance);
        if ($idx !== null && $idx > 0) {
            return $current->with(viewDistance: self::VIEW_DISTANCE_LEVELS[$idx - 1]);
        }

        $step = self::stepUp($current, AdaptiveSlot::AfterShadows);
        if ($step !== null) {
            return $step;
        }

        $next = match ($current->shadowQuality) {
            ShadowQuality::Off => ShadowQuality::Low,
            ShadowQuality::Low => ShadowQuality::Medium,
            ShadowQuality::Medium => ShadowQuality::High,
            ShadowQuality::High => null,
        };
        if ($next !== null) {
            return $current->with(shadowQuality: $next);
        }

        $aoUp = match ($current->ambientOcclusion) {
            ScreenSpaceAO::Off => ScreenSpaceAO::Low,
            ScreenSpaceAO::Low => ScreenSpaceAO::Medium,
            ScreenSpaceAO::Medium => ScreenSpaceAO::High,
            ScreenSpaceAO::High => null,
        };
        if ($aoUp !== null) {
            return $current->with(ambientOcclusion: $aoUp);
        }

        if ($current->shadingRate === ShadingRate::Quarter) {
            return $current->with(shadingRate: ShadingRate::Half);
        }

        $step = self::stepUp($current, AdaptiveSlot::AfterRenderScale);
        if ($step !== null) {
            return $step;
        }

        $idx = self::indexFloat(self::RENDER_SCALE_LEVELS, $current->renderScale);
        if ($idx !== null && $idx > 0) {
            return $current->with(renderScale: self::RENDER_SCALE_LEVELS[$idx - 1]);
        }

        if ($current->shadingRate === ShadingRate::Half) {
            return $current->with(shadingRate: ShadingRate::Full);
        }

        $step = self::stepUp($current, AdaptiveSlot::AfterReflections);
        if ($step !== null) {
            return $step;
        }

        if ($current->surfaceRelief === SurfaceRelief::Cavity) {
            return $current->with(surfaceRelief: SurfaceRelief::Parallax);
        }

        $ssrUp = match ($current->ssr) {
            ScreenSpaceReflections::Off  => ScreenSpaceReflections::Low,
            ScreenSpaceReflections::Low  => ScreenSpaceReflections::High,
            ScreenSpaceReflections::High => null,
        };
        if ($ssrUp !== null) {
            return $current->with(ssr: $ssrUp);
        }

        if (!$current->volumetricFog) {
            return $current->with(volumetricFog: true);
        }

        return self::stepUp($current, AdaptiveSlot::First);
    }

    /**
     * @param list<float> $levels
     */
    private static function indexFloat(array $levels, float $value): ?int
    {
        $bestIdx = null;
        $bestDist = INF;
        foreach ($levels as $i => $level) {
            $d = abs($level - $value);
            if ($d < $bestDist) {
                $bestDist = $d;
                $bestIdx = $i;
            }
        }
        return $bestIdx;
    }

    /**
     * @param list<int> $levels
     */
    private static function indexInt(array $levels, int $value): ?int
    {
        foreach ($levels as $i => $level) {
            if ($level === $value) {
                return $i;
            }
        }
        return null;
    }
}
