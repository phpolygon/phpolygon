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
 * Variation of a large tiled surface (paving, stone floors) by WORLD position, without per-tile geometry: each tile of a
 * grid in world xz gets its own brightness and roughness jitter and a small tilt of its normal, and low-frequency patches
 * of wear darken and roughen it. Set on a {@see Material::withSurfaceVariation()}; the material still draws in one call.
 *
 * The grid is the game's statement of where the tiles are: `$tileX` x `$tileZ` metres per tile, turned by `$yaw` about
 * (`$originX`, `$originZ`), every second row shifted by `$rowOffset` of a tile (0.5 = running bond). Give the grid an origin
 * near the surface: a hash of a cell index far from the origin (a city 1200 m out) loses precision. For the engine's
 * 'bricks' normal pattern in world metres {@see forBricks()} derives the grid, so the jitter follows the joints the pattern draws.
 *
 * Vio mesh shader only; a Lite-tier program leaves it out, `GraphicsSettings::$effects['surface_variation'] = false`
 * switches it off for every material (the frames are then those without it), and a program is built with it only while a
 * registered material uses it ({@see ShaderPath::SurfaceVariation}).
 */
final readonly class SurfaceVariation
{
    /** Effect setting and register entry name. */
    public const string EFFECT = 'surface_variation';

    public function __construct(
        public float $tileX,
        public float $tileZ,
        public float $yaw = 0.0,
        public float $rowOffset = 0.0,
        public float $originX = 0.0,
        public float $originZ = 0.0,
        /** +-share of brightness per tile (0.1 = a tile is up to 10 % lighter or darker). */
        public float $tint = 0.1,
        /** +- roughness per tile. */
        public float $roughness = 0.1,
        /** Largest tilt of a tile's normal (a slope, 0.05 = about 3 degrees). */
        public float $tilt = 0.05,
        /** 0..1 strength of the worn / stained patches. */
        public float $patches = 0.0,
        /** Metres across one patch. */
        public float $patchScale = 6.0,
        /** Another number, another pattern. */
        public float $seed = 0.0,
        /** Which cells vary: the tile grid above, or the cells of a normal pattern, see {@see SurfaceCells}. */
        public SurfaceCells $cells = SurfaceCells::Tiles,
    ) {
        if ($tileX <= 0.0 || $tileZ <= 0.0 || $patchScale <= 0.0) {
            throw new \InvalidArgumentException('SurfaceVariation: tile and patch sizes must be positive');
        }
        if ($tint < 0.0 || $tint > 0.5 || $roughness < 0.0 || $roughness > 0.5 || $tilt < 0.0 || $tilt > 0.3 || $patches < 0.0 || $patches > 1.0) {
            throw new \InvalidArgumentException('SurfaceVariation: tint and roughness 0..0.5, tilt 0..0.3, patches 0..1');
        }
    }

    /**
     * The grid of the 'bricks' normal pattern laid out in world metres ({@see Material::withPatternWorldScale()} with
     * `$worldAlong` / `$worldUp` pattern units per metre, `$normalScale` = {@see Material::$normalScale}): a brick is
     * 0.5 / (scale x along) metres long and 1 / (scale x up) wide, every second row shifted by half a brick; the mortar is
     * 6 % of a brick on each side of its edge.
     */
    public static function forBricks(
        float $normalScale,
        float $worldAlong,
        ?float $worldUp = null,
        float $yaw = 0.0,
        float $originX = 0.0,
        float $originZ = 0.0,
        float $tint = 0.1,
        float $roughness = 0.1,
        float $tilt = 0.05,
        float $patches = 0.0,
        float $patchScale = 6.0,
        float $seed = 0.0,
    ): self {
        $up = $worldUp ?? $worldAlong;
        if ($normalScale <= 0.0 || $worldAlong <= 0.0 || $up <= 0.0) {
            throw new \InvalidArgumentException('SurfaceVariation::forBricks needs a pattern world scale (> 0)');
        }

        return new self(0.5 / ($normalScale * $worldAlong), 1.0 / ($normalScale * $up), $yaw, 0.5, $originX, $originZ, $tint, $roughness, $tilt, $patches, $patchScale, $seed, SurfaceCells::Bricks);
    }

    /** The hexagons of the 'hexagons' normal pattern, read where the pattern reads them; the origin only places the wear patches. */
    public static function forHexagons(float $originX = 0.0, float $originZ = 0.0, float $tint = 0.1, float $roughness = 0.1, float $tilt = 0.05, float $patches = 0.0, float $patchScale = 6.0, float $seed = 0.0): self
    {
        return new self(1.0, 1.0, 0.0, 0.0, $originX, $originZ, $tint, $roughness, $tilt, $patches, $patchScale, $seed, SurfaceCells::Hexagons);
    }

    /** The irregular slabs of the 'cracked' normal pattern, like {@see forHexagons()}. */
    public static function forCracked(float $originX = 0.0, float $originZ = 0.0, float $tint = 0.1, float $roughness = 0.1, float $tilt = 0.05, float $patches = 0.0, float $patchScale = 6.0, float $seed = 0.0): self
    {
        return new self(1.0, 1.0, 0.0, 0.0, $originX, $originZ, $tint, $roughness, $tilt, $patches, $patchScale, $seed, SurfaceCells::Cracked);
    }

    /** The register entry: tier Low, cost not measured, still under reduced motion, no flash. */
    public static function definition(): EffectDefinition
    {
        return new EffectDefinition(self::EFFECT, EffectTier::Low, null, EffectFallback::Same, EffectFallback::Off, ReducedMotion::Static, FlashClass::None);
    }

    /** Adds the entry when the register does not hold one yet (a game entry of the same name wins). */
    public static function register(): void
    {
        if (EffectRegistry::get(self::EFFECT) === null) {
            EffectRegistry::register(self::definition());
        }
    }

    /**
     * The three vec4 uniforms of the mesh shader.
     *
     * @return array{0: list<float>, 1: list<float>, 2: list<float>}
     */
    public function uniforms(): array
    {
        return [
            [$this->tileX, $this->tileZ, $this->yaw, $this->rowOffset],
            [$this->tint, $this->roughness, $this->tilt, $this->patches],
            [$this->patchScale, $this->originX, $this->originZ, $this->seed],
        ];
    }
}
