<?php

declare(strict_types=1);

namespace PHPolygon\Rendering;

/**
 * One look of a {@see SurfacePalette}: what a part of a shared mesh shows instead of a material of its own.
 * Colours are linear, like {@see Material::$albedo}.
 */
final readonly class PaletteEntry
{
    public function __construct(
        public Color $albedo,
        public float $roughness = 1.0,
        public float $metallic = 0.0,
        public ?Color $emission = null,
    ) {}

    /** The look of a material's constants (albedo, roughness, metallic, emission); textures and shading modes are not read. */
    public static function fromMaterial(Material $material): self
    {
        $e = $material->emission;
        $emits = $e->r > 0.0 || $e->g > 0.0 || $e->b > 0.0;

        return new self($material->albedo, $material->roughness, $material->metallic, $emits ? $e : null);
    }
}
