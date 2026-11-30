<?php

declare(strict_types=1);

namespace PHPolygon\Rendering\Command;

use PHPolygon\Math\Mat4;
use PHPolygon\Rendering\RenderLayers;

readonly class DrawMesh
{
    public function __construct(
        public string $meshId,
        public string $materialId,
        public Mat4 $modelMatrix,
        /** When true, skip this draw in the deferred G-buffer prepass (no SSAO/SDF-AO/SSR). */
        public bool $excludeFromGbuffer = false,
        /**
         * World matrix this entity was drawn with in the previous frame, for
         * per-object motion vectors. Null when it did not move (or was not drawn
         * last frame): its motion then comes from the camera alone.
         */
        public ?Mat4 $prevModelMatrix = null,
        /**
         * False keeps this draw out of the shadow-map pass (it still renders
         * and receives shadows). Set from MeshRenderer::$castShadows.
         */
        public bool $castShadows = true,
        /**
         * Three floats for `v_instance_params`, null = zeros; for a draw of many
         * instances see InstanceParams. Needs ProcModeShaderRegistry::enableInstanceParams().
         *
         * @var list<float>|null
         */
        public ?array $params = null,
        /**
         * True for a VisibilityService shadow caster outside the camera's
         * view (see VisibilityService::shadowOnlyEntities()): the renderer's
         * camera passes (prepass, opaque, meshlets, transparent) must skip
         * this draw entirely, but the shadow pass - which reads the full,
         * unfiltered command list - still finds and casts it. Minimap,
         * planar reflection and the ray-traced scene collector read the full
         * list too and are unaffected: a shadow-only draw may legitimately
         * be visible from THEIR viewpoint even though it is not from the
         * main camera's.
         */
        public bool $shadowOnly = false,
        /**
         * {@see \PHPolygon\Rendering\RenderLayers} bits of this draw. Only planar
         * mirrors choose by layer ({@see SetPlanarMirror::$layerMask}); the camera,
         * the shadow pass and the water reflection draw every layer.
         */
        public int $layers = RenderLayers::WORLD,
        /**
         * Cast a shadow only while the caster is within this many metres of the
         * shadow camera (the viewer), measured from the model origin minus the mesh's
         * own radius; 0 (default) = no limit. Lets a game keep small props out of the
         * far cascades without a second, shadow-less command. Applies to the sun's
         * cascades; the local-light shadows use their own range.
         */
        public float $shadowMaxDistance = 0.0,
        /**
         * Caster class, a small id the game chooses (0 = none). GraphicsSettings::
         * $shadowCascades maps a class to a maximum distance, so a quality setting can
         * trim "all props" or "all vegetation" without touching the commands. The
         * stricter of this draw's {@see $shadowMaxDistance} and its class limit applies.
         */
        public int $shadowClass = 0,
        /**
         * The caster does not move (until the world is rebuilt): with
         * ShadowCascades::$staticCache it is rendered into the cached static shadow map
         * of each cascade instead of every frame. Keep the same Mat4 object for as long as the
         * caster stands still - a new object counts as a change. Ignored without the cache.
         */
        public bool $shadowStatic = false,
    ) {}
}
