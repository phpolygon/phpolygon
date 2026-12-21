<?php

declare(strict_types=1);

namespace PHPolygon\Character;

use PHPolygon\Rendering\SurfacePalette;

/**
 * How a merged figure uses a {@see SurfacePalette}: parts whose material id is one of the palette's keys join ONE
 * mesh drawn with `$materialId` (the material of {@see SurfacePalette::install()}), their vertices carrying the UV of
 * their entry's cell. Parts with another material (a visor, a textured face) keep a group of their own.
 *
 * `$unifyShadows`: parts that must not cast a shadow (eyes, mouth) normally cannot share a mesh with parts that do,
 * so a figure would still be two meshes. With this set they join the palette mesh, which then casts as a whole; the
 * face parts sit inside the head's silhouette, so the shadow does not change visibly.
 */
final readonly class PaletteBinding
{
    public function __construct(
        public SurfacePalette $palette,
        public string $materialId,
        public bool $unifyShadows = false,
    ) {
        if ($materialId === '') {
            throw new \InvalidArgumentException('PaletteBinding: the palette material needs an id.');
        }
    }
}
