<?php

declare(strict_types=1);

namespace PHPolygon\Rendering;

use PHPolygon\Rendering\Effects\EffectDefinition;
use PHPolygon\Rendering\Effects\EffectFallback;
use PHPolygon\Rendering\Effects\EffectRegistry;
use PHPolygon\Rendering\Effects\EffectTier;
use PHPolygon\Rendering\Effects\FlashClass;
use PHPolygon\Rendering\Effects\ReducedMotion;

/**
 * Lets a material's emission change over time in the vio mesh shader ({@see Material::withEmissionFlicker()}): pulse, blink or
 * irregular flicker, on the engine's animation clock, without a system touching materials.
 *
 * The brightness is `1 - depth x (1 - w(t))` of the emission, w in 0..1, so `$depth` 1 goes dark in the troughs and 0 is steady.
 * `$phaseComponent` (0, 1, 2 = x, y, z of the instance's {@see MeshRenderer::$shaderParams} / batch parameters) offsets the phase
 * per object so a row of lamps does not blink in step; it needs
 * {@see \PHPolygon\Rendering\ProcModeShaderRegistry::enableInstanceParams()} before the first compile, without it every instance
 * shares the material's phase. `$seed` offsets the phase of the whole material.
 *
 * The player's comfort options win: with reduced motion the emission stands steady and full (the calm end image), with the
 * flash limit the rate is held at {@see FLASH_SAFE_HZ} and the depth at {@see FLASH_SAFE_DEPTH} of the game's values.
 * `GraphicsSettings::$effects['emission_flicker'] = false` switches it off for every material. A program contains it only while
 * a registered material uses it, so other scenes are unchanged.
 */
final readonly class EmissionFlicker
{
    /** Effect setting and register entry name. */
    public const string EFFECT = 'emission_flicker';

    /** Highest rate under the flash limit (Hz). */
    public const float FLASH_SAFE_HZ = 2.0;

    /** Deepest change under the flash limit. */
    public const float FLASH_SAFE_DEPTH = 0.5;

    public function __construct(
        public float $hz,
        public float $depth = 0.5,
        public FlickerWaveform $waveform = FlickerWaveform::Sine,
        public float $seed = 0.0,
        public ?int $phaseComponent = null,
    ) {
        if ($hz <= 0.0 || $depth < 0.0 || $depth > 1.0) {
            throw new \InvalidArgumentException('EmissionFlicker: hz must be positive and depth 0..1');
        }
        if ($phaseComponent !== null && ($phaseComponent < 0 || $phaseComponent > 2)) {
            throw new \InvalidArgumentException('EmissionFlicker: the phase component is 0, 1 or 2');
        }
    }

    /** The register entry: tier Low, cost not measured, off under reduced motion, a flashing effect. */
    public static function definition(): EffectDefinition
    {
        return new EffectDefinition(self::EFFECT, EffectTier::Low, null, EffectFallback::Same, EffectFallback::Off, ReducedMotion::Off, FlashClass::Flashing);
    }

    /** Adds the entry when the register does not hold one yet (a game entry of the same name wins). */
    public static function register(): void
    {
        if (EffectRegistry::get(self::EFFECT) === null) {
            EffectRegistry::register(self::definition());
        }
    }

    /**
     * The shader's values: `[rate Hz, depth, waveform, seed]` and the phase source (0 none, 1..3 = instance component x..z).
     * All zero depth = steady.
     *
     * @return array{0: list<float>, 1: float}
     */
    public function uniforms(bool $reducedMotion, bool $flashLimit): array
    {
        $hz = $flashLimit ? min($this->hz, self::FLASH_SAFE_HZ) : $this->hz;
        $depth = $reducedMotion ? 0.0 : ($flashLimit ? min($this->depth, self::FLASH_SAFE_DEPTH) : $this->depth);

        return [[$hz, $depth, (float) $this->waveform->value, $this->seed], $this->phaseComponent === null ? 0.0 : (float) $this->phaseComponent + 1.0];
    }
}
