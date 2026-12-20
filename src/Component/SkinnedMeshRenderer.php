<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\EntityRef;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;
use PHPolygon\Geometry\SkinnedMeshData;
use PHPolygon\Rendering\RenderLayers;

/**
 * A skinned figure on an entity with a {@see Transform3D}: one or many meshes of the
 * {@see \PHPolygon\Geometry\SkinnedMeshRegistry} (a body and its parts, each with its
 * material) posed together on the GPU. Drawn by
 * {@see \PHPolygon\System\SkinnedMeshRendererSystem}.
 *
 * The pose comes from, in this order:
 * - a palette the game sets with {@see setPalette()} (its own animation, a baked clip),
 * - the {@see PosePlayer} of {@see $poseEntityId}, or of this entity when that is null
 *   (the rig must have every joint the meshes name),
 * - otherwise the bind pose.
 *
 * LOD steps registered for a part's mesh are applied by the system.
 */
#[Serializable]
#[Category('Rendering')]
class SkinnedMeshRenderer extends AbstractComponent
{
    /**
     * The meshes of the figure. 'castShadows' => false keeps a part out of the shadow maps.
     *
     * @var list<array{mesh: string, material: string, castShadows?: bool}>
     */
    #[Property]
    public array $parts = [];

    #[Property]
    public bool $castShadows = true;

    #[Property]
    public bool $visible = true;

    /** As {@see MeshRenderer::$hiddenFromMainCamera}: a first-person body that still casts and shows in mirrors. */
    #[Property]
    public bool $hiddenFromMainCamera = false;

    /** As {@see MeshRenderer::$renderLayers}. */
    #[Property]
    public int $renderLayers = RenderLayers::WORLD;

    /** Entity whose {@see PosePlayer} poses this figure; null = this entity's own. */
    #[Property]
    #[EntityRef]
    public ?int $poseEntityId = null;

    /** Packed palette set by the game; runtime state, not saved. */
    private ?string $palette = null;

    public function __construct(string $meshId = '', string $materialId = '', bool $castShadows = true, ?int $poseEntityId = null)
    {
        if ($meshId !== '') {
            $this->addPart($meshId, $materialId);
        }
        $this->castShadows = $castShadows;
        $this->poseEntityId = $poseEntityId;
    }

    /** @return $this */
    public function addPart(string $meshId, string $materialId, bool $castShadows = true): self
    {
        $part = ['mesh' => $meshId, 'material' => $materialId];
        if (!$castShadows) {
            $part['castShadows'] = false;
        }
        $this->parts[] = $part;

        return $this;
    }

    /**
     * Pose the figure from the game's own palette: 16 floats per joint of the parts' meshes
     * ({@see SkinnedMeshData::palette()}) or the same packed
     * ({@see SkinnedMeshData::packPalette()}); null returns to the PosePlayer / bind pose.
     * Floats are packed here, once per call. Figures given the same bytes share one
     * palette on the GPU.
     *
     * @param list<float>|string|null $palette
     */
    public function setPalette(array|string|null $palette): void
    {
        if (is_array($palette)) {
            $palette = SkinnedMeshData::packPalette($palette);
        }
        if ($palette !== null && ($palette === '' || strlen($palette) % 64 !== 0)) {
            throw new \InvalidArgumentException('SkinnedMeshRenderer: a palette has 16 floats per joint');
        }
        $this->palette = $palette;
    }

    /** The packed palette set with {@see setPalette()}, null without one. */
    public function palette(): ?string
    {
        return $this->palette;
    }
}
