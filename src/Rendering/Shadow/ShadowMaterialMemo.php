<?php

declare(strict_types=1);

namespace PHPolygon\Rendering\Shadow;

use PHPolygon\Rendering\Material;

/**
 * What the shadow collectors ask of a draw's material, answered once per material id and frame:
 * the material, whether it may cast a shadow at all (registered, alpha of at least 0.9, not a
 * sky / sun / moon / cloud / precipitation surface) and whether it glows (a light source itself,
 * which casts no shadow for local lights). A scene holds thousands of draws over a few dozen
 * materials; the collectors otherwise repeat a registry lookup, an id-prefix test and the
 * emission test for every one of them, up to three times a frame.
 *
 * Pure PHP. The renderer clears it at the start of every frame; a material changed between
 * frames is therefore seen at once.
 */
final class ShadowMaterialMemo
{
    /** @var array<string, array{0: ?Material, 1: bool, 2: bool}> material id => material, eligible, emits */
    private array $byId = [];

    public function beginFrame(): void
    {
        $this->byId = [];
    }

    /**
     * The tuple of $materialId, or null when it was not looked up this frame.
     *
     * @return array{0: ?Material, 1: bool, 2: bool}|null
     */
    public function get(string $materialId): ?array
    {
        return $this->byId[$materialId] ?? null;
    }

    /**
     * Remember the answer for $materialId.
     *
     * @param bool $casts the id is not one of the surfaces that never cast a shadow
     * @param bool $emits the material glows
     * @return array{0: ?Material, 1: bool, 2: bool}
     */
    public function put(string $materialId, ?Material $material, bool $casts, bool $emits): array
    {
        $eligible = $material !== null && !($material->alpha < 0.9) && $casts;

        return $this->byId[$materialId] = [$material, $eligible, $material !== null && $emits];
    }
}
