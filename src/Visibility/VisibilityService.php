<?php

declare(strict_types=1);

namespace PHPolygon\Visibility;

use PHPolygon\Component\DirectionalLight;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\MeshRendererChangeQueue;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\ComponentInterface;
use PHPolygon\ECS\World;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\Command\SetFog;
use PHPolygon\Rendering\Frustum;
use PHPolygon\Rendering\MeshBounds;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\StaticChunks;
use PHPolygon\Rendering\SunCasterVolume;
use PHPolygon\Rendering\ViewVolume;
use PHPolygon\Runtime\PerfProfiler;
use PHPolygon\System\Transform3DSystem;

/**
 * The engine's single answer to "what is in the view this frame" - built for
 * the plan "die Engine prueft selbst, was im Sichtfeld ist" (2026-11-11).
 * Owns a {@see SpatialIndex} of every MeshRenderer+Transform3D pair in a
 * World and classifies it against the current camera once per frame via
 * {@see beginFrame()} (or {@see beginFrameFrom()}, which derives the camera/
 * fog/light inputs from a World + RenderCommandList itself).
 *
 * One instance per World, resolved through {@see forWorld()} rather than
 * constructed directly - Engine (`$engine->visibility`), Renderer3DSystem
 * (which many tests construct standalone, without an Engine) and every other
 * render-phase consumer resolve the SAME instance for a given World this
 * way, with no required constructor wiring on any side.
 *
 * Phase 3 of the visibility plan made EVERY render-phase system that used to
 * compute its own frustum (Camera3DSystem's consumers: GrassSystem,
 * FoliageInstanceSystem, LightConeSystem, ParticleSystem, Renderer3DSystem's
 * point/spot/rect lights) call {@see beginFrameFrom()} as the first thing
 * their own render() does, then query testSphere()/sees()/visibleEntities().
 * Registration order no longer matters: beginFrame() memoizes on its own
 * inputs (camera matrices by identity, fog far, light direction, the
 * SpatialIndex's version counter) so the FIRST caller each frame does the
 * real work and every later caller with the same inputs is a cheap no-op -
 * see $viewMemoHits/$casterMemoHits and the 'visibility.begin_frame'
 * profiler span.
 *
 * Maintenance is event-driven, never a per-frame full scan:
 *  - World::observe() on Transform3D and MeshRenderer attach/detach keeps
 *    the index in step with the entity population (see bindToWorld());
 *  - Transform3DSystem::drainMovedSinceLastDrain(), if a Transform3DSystem
 *    is registered on the World, refreshes moved entries;
 *  - MeshRenderer's $visible/$meshId set hooks (via MeshRendererChangeQueue)
 *    refresh/remove an entry when a mesh is swapped or blinked.
 */
final class VisibilityService
{
    /** @var \WeakMap<World, self>|null */
    private static ?\WeakMap $instances = null;

    public static function forWorld(World $world): self
    {
        self::$instances ??= new \WeakMap();
        $service = self::$instances[$world] ??= new self();
        $service->bindToWorld($world);
        return $service;
    }

    private SpatialIndex $index;

    private MeshRendererChangeQueue $meshChangeQueue;

    private bool $bound = false;

    /** The static-chunk registry of this World, when one exists (see {@see StaticChunks}). */
    private ?StaticChunks $chunks = null;

    /**
     * Entity id => chunk handle for every entity a static chunk owns. Such an entity has no
     * SpatialIndex entry of its own: the chunk's entry stands for it.
     *
     * @var array<int, int>
     */
    private array $chunkOf = [];

    /**
     * Handles of the chunk entries in the index (negative, never an entity id).
     *
     * @var array<int, true>
     */
    private array $chunkHandles = [];

    private ?World $boundWorld = null;

    /** The current frame's camera, or null when beginFrame() ran without one (or PHPOLYGON_NO_CULL=1). */
    private ?ViewVolume $currentVolume = null;

    /**
     * Handles visible this frame, or null when $currentVolume is null -
     * meaning every registered, non-dormant entry is visible (there is
     * nothing to cull against).
     *
     * @var array<int, true>|null
     */
    private ?array $visibleSet = null;

    /**
     * Cell keys that are INSIDE or INTERSECTED this frame - backs tierAt()'s stub.
     *
     * @var array<string, true>
     */
    private array $visibleCellKeys = [];

    /**
     * Entity-kind handles that cast a shadow but are not this frame's
     * $visibleSet - what Renderer3DSystem adds as extra DrawMesh(shadowOnly:
     * true) commands so VioRenderer3D's collectShadowDraws() (which reads
     * the full, unfiltered command list) finds them even though they never
     * reach the camera's own passes. Empty whenever there is no directional
     * light or nothing is being culled (every registered entry is already
     * "visible" - see classifyCasters()).
     *
     * @var array<int, true>
     */
    private array $shadowOnlySet = [];

    /** Below this bounding-sphere radius (world metres) a caster is not worth a shadow draw; 0 = never sieved by size. See setMinShadowCasterRadius(). */
    private float $minShadowCasterRadius = 0.0;

    private ?OcclusionSource $occlusion = null;

    // --- View memo: skip reclassification when nothing that feeds it changed ---
    private bool $hasViewMemo = false;
    private ?Mat4 $memoView = null;
    private ?Mat4 $memoProjection = null;
    private bool $memoNoCull = false;
    private ?float $memoFogFar = null;
    private int $memoViewIndexVersion = -1;
    private int $viewMemoHits = 0;
    private int $viewMemoMisses = 0;

    // --- Caster memo: additionally invalidated whenever the view memo missed, since caster eligibility reads $visibleSet ---
    private bool $hasCasterMemo = false;
    private ?float $memoLightX = null;
    private ?float $memoLightY = null;
    private ?float $memoLightZ = null;
    private float $memoCasterOrthoSize = 0.0;
    private int $memoCasterResolution = 0;
    private int $memoCasterIndexVersion = -1;
    private int $memoDormancyVersion = -1;
    private int $casterMemoHits = 0;
    private int $casterMemoMisses = 0;

    /** @var list<array{0: float, 1: float, 2: float, 3: float}>|null the sun's caster volume of the last classification */
    private ?array $casterPlanes = null;

    public function __construct()
    {
        $this->index = new SpatialIndex();
        $this->meshChangeQueue = new MeshRendererChangeQueue();
    }

    /**
     * Classifies the index against this frame's camera (and, with $lightDir,
     * the sun's shadow-caster volume). Pass null for $view/$projection when
     * no camera is active (or PHPOLYGON_NO_CULL=1 is set) - nothing is
     * culled then, matching the engine's existing diagnostic convention.
     *
     * $fogFar caps the visible set at that surface distance from the camera
     * (never applied to shadow casters - a caster beyond the fog still
     * shadows what is in front of it); null (no active SetFog) means no cap.
     * $casterOrthoSize/$casterResolution size the caster prism exactly like
     * VioRenderer3D's largest cascade - override them to match a renderer
     * whose shadow settings differ from {@see SunCasterVolume}'s defaults.
     *
     * Idempotent per set of inputs within the same SpatialIndex state - see
     * the class docblock. Most callers should use {@see beginFrameFrom()}
     * instead, which derives these from a World + RenderCommandList.
     */
    public function beginFrame(
        ?Mat4 $view,
        ?Mat4 $projection,
        ?Vec3 $lightDir = null,
        ?float $fogFar = null,
        float $casterOrthoSize = SunCasterVolume::DEFAULT_ORTHO_SIZE,
        int $casterResolution = SunCasterVolume::DEFAULT_RESOLUTION,
    ): void {
        PerfProfiler::begin('visibility.begin_frame');
        try {
            PerfProfiler::begin('visibility.sync');
            $this->syncFromWorld();
            $this->chunks?->refresh();
            PerfProfiler::end();
            $indexVersion = $this->index->version();
            $noCull = getenv('PHPOLYGON_NO_CULL') === '1';

            $viewUnchanged = $this->hasViewMemo
                && $this->memoNoCull === $noCull
                && $this->memoView === $view
                && $this->memoProjection === $projection
                && $this->memoFogFar === $fogFar
                && $this->memoViewIndexVersion === $indexVersion;

            if ($viewUnchanged) {
                $this->viewMemoHits++;
            } else {
                $this->viewMemoMisses++;
                PerfProfiler::begin('visibility.classify_view');
                $this->classifyView($view, $projection, $noCull, $fogFar);
                PerfProfiler::end();
                $this->hasViewMemo = true;
                $this->memoView = $view;
                $this->memoProjection = $projection;
                $this->memoNoCull = $noCull;
                $this->memoFogFar = $fogFar;
                $this->memoViewIndexVersion = $indexVersion;
            }

            $lightX = $lightDir?->x;
            $lightY = $lightDir?->y;
            $lightZ = $lightDir?->z;
            // classifyCasters() leaves a dormant entity out and a wake fires no event, so the memo has to see the
            // dormancy version itself (the visible set is filtered at read time and needs none).
            $dormancyVersion = $this->boundWorld?->dormancyVersion() ?? -1;
            $casterUnchanged = $viewUnchanged
                && $this->hasCasterMemo
                && $this->memoDormancyVersion === $dormancyVersion
                && $this->memoLightX === $lightX
                && $this->memoLightY === $lightY
                && $this->memoLightZ === $lightZ
                && $this->memoCasterOrthoSize === $casterOrthoSize
                && $this->memoCasterResolution === $casterResolution
                && $this->memoCasterIndexVersion === $indexVersion;

            if ($casterUnchanged) {
                $this->casterMemoHits++;
            } else {
                $this->casterMemoMisses++;
                PerfProfiler::begin('visibility.classify_casters');
                $this->classifyCasters($lightDir, $casterOrthoSize, $casterResolution);
                PerfProfiler::end();
                $this->hasCasterMemo = true;
                $this->memoLightX = $lightX;
                $this->memoLightY = $lightY;
                $this->memoLightZ = $lightZ;
                $this->memoCasterOrthoSize = $casterOrthoSize;
                $this->memoCasterResolution = $casterResolution;
                $this->memoCasterIndexVersion = $indexVersion;
                $this->memoDormancyVersion = $dormancyVersion;
            }
        } finally {
            PerfProfiler::end();
        }
    }

    /**
     * Makes sure the classification belongs to THIS camera, for a caller that only needs the view
     * (a frustum test against the camera, e.g. {@see \PHPolygon\System\LightConeSystem::cones()})
     * and does not know the frame's fog cap or sun. When the memo already holds exactly this
     * camera (same matrix instances) the frame's fog and sun are kept, so the call is a memo hit
     * - or, if the index changed since, a reclassification that still carries them. Calling
     * {@see beginFrame()} here with its defaults would classify without fog and sun and make the
     * next full caller of the frame classify again: two extra classifications per frame.
     * For any other camera this is exactly beginFrame($view, $projection).
     */
    public function beginFrameForView(?Mat4 $view, ?Mat4 $projection): void
    {
        if (!$this->hasViewMemo || $this->memoView !== $view || $this->memoProjection !== $projection) {
            $this->beginFrame($view, $projection);
            return;
        }
        $light = $this->hasCasterMemo && $this->memoLightX !== null && $this->memoLightY !== null && $this->memoLightZ !== null
            ? new Vec3($this->memoLightX, $this->memoLightY, $this->memoLightZ)
            : null;
        $this->beginFrame(
            $view,
            $projection,
            $light,
            $this->memoFogFar,
            $this->memoCasterOrthoSize,
            $this->memoCasterResolution,
        );
    }

    /**
     * Derives beginFrame()'s inputs from a frame's command list and world:
     * the most recently queued {@see SetCamera} and {@see SetFog}, and the
     * direction of the first lit DirectionalLight (one sun drives shadows,
     * same assumption VioRenderer3D's own shadow pass makes picking "the
     * brightest directional light"). This is the entry point every
     * render-phase system should call first - see the class docblock on why
     * registration order then stops mattering.
     */
    public function beginFrameFrom(World $world, RenderCommandList $commands): void
    {
        $camera = $commands->lastOfType(SetCamera::class);
        $fog = $commands->lastOfType(SetFog::class);
        $lightDir = null;
        foreach ($world->componentPool(DirectionalLight::class) as $light) {
            if ($light instanceof DirectionalLight && $light->intensity > 0.0) {
                $lightDir = $light->direction;
                break;
            }
        }
        $this->beginFrame($camera?->viewMatrix, $camera?->projectionMatrix, $lightDir, $fog?->far);
    }

    /**
     * Below this bounding-sphere radius (world metres) a caster is excluded
     * from {@see shadowOnlyEntities()} - the plan's "Texel-Schwelle für
     * kleine Werfer". This is an absolute-size approximation, not a true
     * projected-texel measure (that needs the renderer's actual cascade size
     * and shadow-map resolution, which this engine-level service does not
     * own) - 0.0 (the default) never sieves by size. A game with its own
     * sourced threshold (e.g. a minimum caster height) sets it here instead
     * of the engine guessing one.
     */
    public function setMinShadowCasterRadius(float $metres): void
    {
        $this->minShadowCasterRadius = max(0.0, $metres);
        // The memo does not key on it: a still camera would keep the sets of the old threshold.
        $this->invalidate();
    }

    /** Plugs in an optional occluder - see {@see OcclusionSource}. Null (default) occludes nothing. */
    public function setOcclusionSource(?OcclusionSource $source): void
    {
        $this->occlusion = $source;
        $this->invalidate();
    }

    /**
     * Whether a camera that did not move may be handed the same matrix instances again (see
     * {@see \PHPolygon\System\Camera3DSystem}). Not with an occluder: what it hides can change while the camera
     * stands still, and the memo cannot see that.
     */
    public function allowsStillMatrices(): bool
    {
        return $this->occlusion === null;
    }

    /**
     * Every visible Entity-kind handle this frame, dormant ones excluded -
     * what Renderer3DSystem iterates instead of its former full MeshRenderer
     * pool scan.
     *
     * @return list<int>
     */
    public function visibleEntities(): array
    {
        $world = $this->boundWorld;
        $candidates = $this->visibleSet === null ? $this->index->allHandles() : array_keys($this->visibleSet);

        $out = [];
        foreach ($candidates as $handle) {
            $entry = $this->index->entry($handle);
            if ($entry === null || $entry['kind'] !== EntryKind::Entity) {
                continue;
            }
            if ($world !== null && $world->isDormant($handle)) {
                // setEntityDormant() fires no attach/detach event, so dormancy
                // can only be checked here, at read time - see World::setEntityDormant().
                continue;
            }
            $out[] = $handle;
        }
        return $out;
    }

    /**
     * Binds the static-chunk registry of this World; called once by {@see StaticChunks::forWorld()}.
     */
    public function attachChunks(StaticChunks $chunks): void
    {
        $this->chunks = $chunks;
    }

    /**
     * A static chunk takes these entities over: their own index entries go, the chunk's entry
     * (registered by the caller under $handle) stands for them. Later change notifications of
     * the entities reach the chunk instead of the index.
     *
     * @param list<int> $entityIds
     */
    public function claimMembers(array $entityIds, int $handle): void
    {
        $this->chunkHandles[$handle] = true;
        foreach ($entityIds as $id) {
            $this->chunkOf[$id] = $handle;
            $this->index->remove($id);
        }
    }

    /** Hands one entity back to the per-entity path (it was moved, or its chunk was released). */
    public function releaseMember(int $entityId): void
    {
        unset($this->chunkOf[$entityId]);
        $this->tryRegister($entityId);
    }

    /** A chunk entry is gone from the index (the caller removed it); forget its handle. */
    public function forgetChunk(int $handle): void
    {
        unset($this->chunkHandles[$handle]);
        $this->index->remove($handle);
    }

    /**
     * Chunk handles visible this frame (dormancy plays no part: a chunk is not an entity).
     * O(number of chunks), empty and O(1) without any.
     *
     * @return list<int>
     */
    public function visibleChunks(): array
    {
        if ($this->chunkHandles === []) {
            return [];
        }
        if ($this->visibleSet === null) {
            return array_keys($this->chunkHandles);
        }
        $out = [];
        foreach ($this->chunkHandles as $handle => $_) {
            if (isset($this->visibleSet[$handle])) {
                $out[] = $handle;
            }
        }
        return $out;
    }

    /**
     * Chunk handles outside {@see visibleChunks()} that still reach the sun's caster volume:
     * what the renderer draws as shadow-only records.
     *
     * @return list<int>
     */
    public function shadowOnlyChunks(): array
    {
        if ($this->chunkHandles === [] || $this->shadowOnlySet === []) {
            return [];
        }
        $out = [];
        foreach ($this->chunkHandles as $handle => $_) {
            if (isset($this->shadowOnlySet[$handle])) {
                $out[] = $handle;
            }
        }
        return $out;
    }

    /**
     * Chunk handles a second view (a planar mirror, $planes in world space) sees that neither
     * the camera nor the sun's shadow-only set already holds; empty when nothing is culled.
     *
     * @param list<array{0: float, 1: float, 2: float, 3: float}> $planes
     * @return list<int>
     */
    public function chunksInVolume(array $planes): array
    {
        if ($this->chunkHandles === [] || $this->visibleSet === null) {
            return [];
        }
        $out = [];
        foreach ($this->chunkHandles as $handle => $_) {
            if (isset($this->visibleSet[$handle]) || isset($this->shadowOnlySet[$handle])) {
                continue;
            }
            $entry = $this->index->entry($handle);
            if ($entry === null || Frustum::sphereOutside($planes, $entry['x'], $entry['y'], $entry['z'], $entry['radius'])) {
                continue;
            }
            $out[] = $handle;
        }
        return $out;
    }

    /**
     * {@see visibleEntities()} with each entity's index entry (world sphere, flags) as the value:
     * what Renderer3DSystem reads instead of deriving the sphere of every entity again. The
     * entries are the index's own arrays (shared, not copied).
     *
     * @return array<int, array{kind: EntryKind, owner: ?int, cellKey: string, x: float, y: float, z: float, radius: float, unbounded: bool, alwaysVisible: bool, castsShadow: bool}>
     */
    public function visibleEntries(): array
    {
        $world = $this->boundWorld;
        $checkDormant = $world !== null && $world->hasDormantEntities();
        $candidates = $this->visibleSet === null ? $this->index->allHandles() : array_keys($this->visibleSet);

        $out = [];
        foreach ($candidates as $handle) {
            $entry = $this->index->entry($handle);
            if ($entry === null || $entry['kind'] !== EntryKind::Entity) {
                continue;
            }
            if ($checkDormant && $world->isDormant($handle)) {
                continue;
            }
            $out[$handle] = $entry;
        }
        return $out;
    }

    /**
     * Entity-kind handles outside $visibleEntities() (dormant excluded too)
     * that should still cast a sun shadow this frame - see the plan's
     * "Zwei Mengen: visible und shadowCasters" and the class property
     * docblock on $shadowOnlySet. Renderer3DSystem emits these as extra
     * DrawMesh(shadowOnly: true) commands.
     *
     * @return list<int>
     */
    public function shadowOnlyEntities(): array
    {
        // Dormancy is filtered fresh here, not baked into $shadowOnlySet at
        // classification time - World::setEntityDormant() fires no event and
        // does not bump SpatialIndex::version(), so a dormancy change alone
        // would not invalidate the memo (see invalidate() and the Phase 4
        // report for why this bug would otherwise surface once something
        // starts toggling dormancy during live play - visibleEntities()
        // already does this fresh filter, this method did not).
        $world = $this->boundWorld;
        if ($world === null) {
            return array_keys($this->shadowOnlySet);
        }
        $out = [];
        foreach ($this->shadowOnlySet as $handle => $_) {
            if (!$world->isDormant($handle)) {
                $out[] = $handle;
            }
        }
        return $out;
    }

    /**
     * Entity-kind handles that a second view (a planar mirror's frustum, $planes in
     * world space) sees and that neither the camera's visible set nor the sun's
     * shadow-only set already holds: what Renderer3DSystem adds so a mirror shows
     * what lies behind the camera. Dormant entities are left out. Empty when nothing
     * is culled this frame (no camera, PHPOLYGON_NO_CULL): everything is drawn anyway.
     * The fog cap of the camera does not apply here.
     *
     * @param list<array{0: float, 1: float, 2: float, 3: float}> $planes
     * @return list<int>
     */
    public function entitiesInVolume(array $planes): array
    {
        if ($this->visibleSet === null) {
            return [];
        }
        [$insideCells, $intersectedCells] = $this->index->classify($planes);
        $out = [];
        foreach ($insideCells as $cellKey => $_) {
            foreach ($this->index->handlesInCell($cellKey) as $handle) {
                $this->collectVolumeEntity($handle, $out, null);
            }
        }
        foreach ($intersectedCells as $cellKey => $_) {
            foreach ($this->index->handlesInCell($cellKey) as $handle) {
                $this->collectVolumeEntity($handle, $out, $planes);
            }
        }

        return array_keys($out);
    }

    /**
     * @param array<int, true> $out
     * @param list<array{0: float, 1: float, 2: float, 3: float}>|null $planes sphere test, null = already inside
     */
    private function collectVolumeEntity(int $handle, array &$out, ?array $planes): void
    {
        if (isset($this->visibleSet[$handle]) || isset($this->shadowOnlySet[$handle])) {
            return;
        }
        $entry = $this->index->entry($handle);
        if ($entry === null || $entry['kind'] !== EntryKind::Entity) {
            return;
        }
        if ($planes !== null && Frustum::sphereOutside($planes, $entry['x'], $entry['y'], $entry['z'], $entry['radius'])) {
            return;
        }
        if ($this->boundWorld !== null && $this->boundWorld->isDormant($handle)) {
            return;
        }
        $out[$handle] = true;
    }

    public function isVisible(int $handle): bool
    {
        if ($this->boundWorld !== null && $this->boundWorld->isDormant($handle)) {
            return false;
        }
        if ($this->visibleSet === null) {
            return $this->index->has($handle);
        }
        return isset($this->visibleSet[$handle]);
    }

    /**
     * Ad hoc visibility test against the current frame's camera, independent
     * of anything registered in the index: true when $center/$radius
     * intersects the frustum and (if given) lies within $maxDistance of the
     * camera. Always true when no camera is active this frame.
     */
    public function sees(Vec3 $center, float $radius, ?float $maxDistance = null): bool
    {
        if ($this->currentVolume === null) {
            return true;
        }
        if (!$this->currentVolume->containsSphere($center->x, $center->y, $center->z, $radius)) {
            return false;
        }
        if ($maxDistance !== null) {
            $dist = sqrt($this->currentVolume->cameraPosition->distanceSquaredTo($center)) - $radius;
            if ($dist > $maxDistance) {
                return false;
            }
        }
        return true;
    }

    /** Pure frustum test against the current frame's camera; always true when there is none. */
    public function testSphere(float $x, float $y, float $z, float $radius): bool
    {
        return $this->currentVolume === null || $this->currentVolume->containsSphere($x, $y, $z, $radius);
    }

    /**
     * {@see testSphere()} with the rest of what drops a registered entry from the view: the
     * fog cap of this frame and the {@see OcclusionSource}. For a producer that culls what the
     * index does not hold ({@see \PHPolygon\System\SkinnedMeshRendererSystem}).
     */
    public function seesSphere(float $x, float $y, float $z, float $radius): bool
    {
        if ($this->currentVolume === null) {
            return true;
        }

        return $this->currentVolume->containsSphere($x, $y, $z, $radius)
            && !$this->isCulledByFogOrOcclusion(
                ['x' => $x, 'y' => $y, 'z' => $z, 'radius' => $radius, 'unbounded' => false],
                $this->currentVolume->cameraPosition,
                $this->memoFogFar,
            );
    }

    /**
     * Whether a caster with this sphere lies in the sun's caster volume of this frame and is at
     * least {@see setMinShadowCasterRadius()} big: the test behind {@see shadowOnlyEntities()}
     * for a caster the index does not hold. False without a sun or without culling.
     */
    public function castsShadowSphere(float $x, float $y, float $z, float $radius): bool
    {
        return $this->casterPlanes !== null
            && ($this->minShadowCasterRadius <= 0.0 || $radius >= $this->minShadowCasterRadius)
            && !Frustum::sphereOutside($this->casterPlanes, $x, $y, $z, $radius);
    }

    /**
     * Placeholder ahead of Phase 4's real `ActivityTier` enum
     * (Visible/Near/Far/Dormant, per the visibility plan). The only
     * distinction available this phase is whether the cell at (x, z) is part
     * of the current frame's view volume - true for INSIDE or INTERSECTED,
     * false for OUTSIDE or when no camera is active (nothing is excluded,
     * so trivially "in view").
     */
    public function tierAt(float $x, float $z): bool
    {
        if ($this->currentVolume === null) {
            return true;
        }
        return isset($this->visibleCellKeys[SpatialIndex::cellKeyFor($x, $z)]);
    }

    /** The camera this frame renders with, or null without one (or PHPOLYGON_NO_CULL=1). */
    public function frame(): ?ViewVolume
    {
        return $this->currentVolume;
    }

    /**
     * Direct access to the index for a producer that isn't World-driven
     * (future batches/emitters/lights, or a test). Register/update/remove
     * calls made here are reflected by the next beginFrame()/isVisible().
     */
    public function index(): SpatialIndex
    {
        return $this->index;
    }

    /**
     * Forces the next beginFrame()/beginFrameFrom() call to reclassify from
     * scratch, even if its camera/fog/light inputs and SpatialIndex::version()
     * are unchanged from the last call. World::setEntityDormant() (and
     * Phase 4's setEntityTier() moving an entity to/from Dormant) fires no
     * event and does not bump the index version - only the shadow-caster set
     * reads dormancy fresh every call ({@see shadowOnlyEntities()});
     * $visibleSet/$shadowOnlySet's own MEMBERSHIP (which entries were even
     * considered) would otherwise stay stale: a camera held still means the
     * memo would never re-run classifyCasters(), so a caster that just woke
     * from Dormant (never classified while asleep) would never appear.
     * Whoever changes an entity's dormancy/tier should call this if the
     * immediate frame needs to reflect it - {@see \PHPolygon\Activity\ActivitySystem}
     * does. A stale memo self-heals within roughly one SpatialIndex change
     * anyway (any move/attach/detach bumps the version), so this is a
     * correctness fix for a held-still camera, not a general requirement.
     */
    public function invalidate(): void
    {
        $this->hasViewMemo = false;
        $this->hasCasterMemo = false;
    }

    /**
     * Memo hit/miss counters for the view and caster classification passes -
     * diagnostics and tests confirming registration order no longer costs a
     * repeated classification (see the class docblock).
     *
     * @return array{viewHits: int, viewMisses: int, casterHits: int, casterMisses: int}
     */
    public function memoStats(): array
    {
        return [
            'viewHits' => $this->viewMemoHits,
            'viewMisses' => $this->viewMemoMisses,
            'casterHits' => $this->casterMemoHits,
            'casterMisses' => $this->casterMemoMisses,
        ];
    }

    /**
     * Binds to a World the first time this instance sees one (forWorld()
     * resolves one instance per World, so in practice this runs once).
     * Mirrors Transform3DSystem::bindToWorld(): observes attach/detach for
     * both Transform3D and MeshRenderer (either order), and bootstraps every
     * already-attached entity.
     */
    private function bindToWorld(World $world): void
    {
        if ($this->bound) {
            return;
        }
        $this->bound = true;
        $this->boundWorld = $world;

        $world->observe(
            Transform3D::class,
            function (int $id, ComponentInterface $component): void {
                $this->tryRegister($id);
            },
            function (int $id, ComponentInterface $component): void {
                $this->index->remove($id);
                $this->chunks?->memberChanged($id);
            },
        );
        $world->observe(
            MeshRenderer::class,
            function (int $id, ComponentInterface $component): void {
                /** @var MeshRenderer $component */
                $component->bindChangeQueue($id, $this->meshChangeQueue);
                $this->tryRegister($id);
            },
            function (int $id, ComponentInterface $component): void {
                /** @var MeshRenderer $component */
                $component->unbindChangeQueue();
                $this->index->remove($id);
                $this->chunks?->memberChanged($id);
            },
        );

        foreach ($world->aliveEntityIds() as $id) {
            $mesh = $world->tryGetComponent($id, MeshRenderer::class);
            if ($mesh instanceof MeshRenderer) {
                $mesh->bindChangeQueue($id, $this->meshChangeQueue);
            }
            $this->tryRegister($id);
        }
    }

    /**
     * Drains the two event sources that can change an already-registered
     * entry without an attach/detach: Transform3DSystem's accumulated moved
     * list (if a Transform3DSystem is registered on this World - see class
     * docblock) and MeshRenderer's visible/meshId change queue. Both just
     * re-derive the entry from current component state via tryRegister(),
     * which also handles an id that stopped qualifying (detached, hidden) by
     * removing it.
     */
    private function syncFromWorld(): void
    {
        $world = $this->boundWorld;
        if ($world === null) {
            return;
        }

        foreach ($world->getSystems() as $system) {
            if ($system instanceof Transform3DSystem) {
                foreach ($system->drainMovedSinceLastDrain() as $id) {
                    if ($this->chunkOf !== [] && isset($this->chunkOf[$id])) {
                        // A member that really moved leaves its chunk and is an ordinary entity again.
                        $this->chunks?->memberMoved($id);
                        continue;
                    }
                    $this->tryRegister($id);
                }
                break;
            }
        }

        foreach ($this->meshChangeQueue->drain() as $id => $_) {
            $this->tryRegister($id);
        }
        $recordChanged = $this->meshChangeQueue->drainRecord();
        if ($this->chunkOf !== []) {
            foreach ($recordChanged as $id => $_) {
                $this->chunks?->memberChanged($id);
            }
        }
    }

    /**
     * Re-derives (or removes) the SpatialIndex entry for one entity id from
     * its current Transform3D + MeshRenderer state. Used for the initial
     * attach, for every moved/changed id, and is safe to call redundantly
     * (e.g. both components attaching the same tick) - register() replaces
     * any previous entry cleanly.
     */
    private function tryRegister(int $id): void
    {
        $world = $this->boundWorld;
        if ($this->chunkOf !== [] && isset($this->chunkOf[$id])) {
            // Owned by a static chunk: no entry of its own, the chunk rebuilds its records.
            $this->index->remove($id);
            $this->chunks?->memberChanged($id);
            return;
        }
        if ($world === null || !$world->isAlive($id)) {
            $this->index->remove($id);
            return;
        }
        $transform = $world->tryGetComponent($id, Transform3D::class);
        $mesh = $world->tryGetComponent($id, MeshRenderer::class);
        if (!$transform instanceof Transform3D || !$mesh instanceof MeshRenderer || !$mesh->visible) {
            $this->index->remove($id);
            return;
        }

        $sphere = MeshBounds::worldSphere($mesh->meshId, $transform->worldMatrix);
        if ($sphere === null) {
            // Mesh not in MeshRegistry (yet) - unknown extent, never culled.
            // A later meshId change (the hook fires again) re-derives it once
            // the mesh is known.
            $this->index->register($id, 0.0, 0.0, 0.0, 0.0, unbounded: true, castsShadow: $mesh->castShadows);
            return;
        }
        $this->index->register(
            $id,
            $sphere['cx'],
            $sphere['cy'],
            $sphere['cz'],
            $sphere['radius'],
            castsShadow: $mesh->castShadows,
        );
    }

    /**
     * The real work beginFrame() memoizes: cell classification against the
     * camera frustum, the fog-far distance cap, and (gated on $this->occlusion
     * being set - the common case is not) an occluder test. See the class
     * docblock on when this actually runs vs. is skipped as a memo hit.
     */
    private function classifyView(?Mat4 $view, ?Mat4 $projection, bool $noCull, ?float $fogFar): void
    {
        if ($view === null || $projection === null || $noCull) {
            $this->currentVolume = null;
            $this->visibleSet = null;
            $this->visibleCellKeys = [];
            return;
        }

        PerfProfiler::begin('visibility.view.planes');
        $planes = Frustum::planes($projection, $view);
        $eye = $view->inverse()->getTranslation();
        $this->currentVolume = new ViewVolume($view, $projection, $planes, $eye);
        PerfProfiler::end();

        PerfProfiler::begin('visibility.view.cells');
        [$insideCells, $intersectedCells] = $this->index->classify($planes);
        $this->visibleCellKeys = $insideCells + $intersectedCells;
        PerfProfiler::end();

        PerfProfiler::begin('visibility.view.inside');
        $visible = [];
        foreach ($this->index->unboundedHandles() as $handle) {
            $visible[$handle] = true;
        }
        foreach ($this->index->alwaysVisibleHandles() as $handle) {
            $visible[$handle] = true;
        }
        if ($this->occlusion !== null) {
            $this->classifyCellsWithOcclusion($insideCells, $intersectedCells, $eye, $fogFar, $visible);
            PerfProfiler::end();
            $this->visibleSet = $visible;
            return;
        }

        // No occluder: the same tests as isCulledByFogOrOcclusion() and containsSphere(), written out so that
        // a handle costs its own arithmetic and no method call, and the fog test is skipped (or the cell
        // dropped) for a cell that lies wholly inside (outside) the fog distance.
        $entries = $this->index->entryMap();
        foreach ($insideCells as $cellKey => $_) {
            $members = $this->index->cellMembers($cellKey);
            $fog = $fogFar === null ? self::FOG_NONE : $this->fogModeOfCell($cellKey, $eye, $fogFar);
            if ($fog === self::FOG_NONE) {
                $visible += $members;
            } elseif ($fog === self::FOG_TEST) {
                foreach ($members as $handle => $_m) {
                    $e = $entries[$handle];
                    $dx = $e['x'] - $eye->x;
                    $dy = $e['y'] - $eye->y;
                    $dz = $e['z'] - $eye->z;
                    if (sqrt($dx * $dx + $dy * $dy + $dz * $dz) - $e['radius'] > $fogFar) {
                        continue;
                    }
                    $visible[$handle] = true;
                }
            }
        }
        PerfProfiler::end();
        PerfProfiler::begin('visibility.view.intersected');
        foreach ($intersectedCells as $cellKey => $_) {
            $fog = $fogFar === null ? self::FOG_NONE : $this->fogModeOfCell($cellKey, $eye, $fogFar);
            if ($fog === self::FOG_ALL) {
                continue;
            }
            foreach ($this->index->cellMembers($cellKey) as $handle => $_m) {
                $e = $entries[$handle];
                $x = $e['x'];
                $y = $e['y'];
                $z = $e['z'];
                $r = $e['radius'];
                foreach ($planes as $p) {
                    if ($p[0] * $x + $p[1] * $y + $p[2] * $z + $p[3] < -$r) {
                        continue 2;
                    }
                }
                if ($fog === self::FOG_TEST) {
                    $dx = $x - $eye->x;
                    $dy = $y - $eye->y;
                    $dz = $z - $eye->z;
                    if (sqrt($dx * $dx + $dy * $dy + $dz * $dz) - $r > $fogFar) {
                        continue;
                    }
                }
                $visible[$handle] = true;
            }
        }
        PerfProfiler::end();
        $this->visibleSet = $visible;
    }

    private const int FOG_NONE = 0;
    private const int FOG_TEST = 1;
    private const int FOG_ALL = 2;

    /**
     * What the fog distance means for the members of a cell: none of them is beyond it
     * ({@see FOG_NONE}: the farthest point of the cell's box is nearer), all of them are
     * ({@see FOG_ALL}: the nearest point, less the largest radius, is farther), or each has to be
     * tested. The margins keep a rounding difference from ever deciding for a cell what the
     * test of a single handle would have decided otherwise.
     */
    private function fogModeOfCell(string $cellKey, Vec3 $eye, float $fogFar): int
    {
        $c = $this->index->cellExtent($cellKey);
        if ($c === null) {
            return self::FOG_TEST;
        }
        $nx = max($c['minX'] - $eye->x, 0.0, $eye->x - $c['maxX']);
        $ny = max($c['loY'] - $eye->y, 0.0, $eye->y - $c['hiY']);
        $nz = max($c['minZ'] - $eye->z, 0.0, $eye->z - $c['maxZ']);
        if (sqrt($nx * $nx + $ny * $ny + $nz * $nz) - $c['maxRadius'] > $fogFar + 1e-3) {
            return self::FOG_ALL;
        }
        $fx = max(abs($c['minX'] - $eye->x), abs($c['maxX'] - $eye->x));
        $fy = max(abs($c['loY'] - $eye->y), abs($c['hiY'] - $eye->y));
        $fz = max(abs($c['minZ'] - $eye->z), abs($c['maxZ'] - $eye->z));
        if (sqrt($fx * $fx + $fy * $fy + $fz * $fz) < $fogFar - 1e-3) {
            return self::FOG_NONE;
        }
        return self::FOG_TEST;
    }

    /**
     * The cell loops of {@see classifyView()} for a view with an occluder: every handle goes through
     * {@see isCulledByFogOrOcclusion()}.
     *
     * @param array<string, true> $insideCells
     * @param array<string, true> $intersectedCells
     * @param array<int, true> $visible
     */
    private function classifyCellsWithOcclusion(array $insideCells, array $intersectedCells, Vec3 $eye, ?float $fogFar, array &$visible): void
    {
        foreach ($insideCells as $cellKey => $_) {
            foreach ($this->index->handlesInCell($cellKey) as $handle) {
                $entry = $this->index->entry($handle);
                if ($entry !== null && $this->isCulledByFogOrOcclusion($entry, $eye, $fogFar)) {
                    continue;
                }
                $visible[$handle] = true;
            }
        }
        foreach ($intersectedCells as $cellKey => $_) {
            foreach ($this->index->handlesInCell($cellKey) as $handle) {
                $entry = $this->index->entry($handle);
                if ($entry === null || $this->currentVolume === null || !$this->currentVolume->containsSphere($entry['x'], $entry['y'], $entry['z'], $entry['radius'])) {
                    continue;
                }
                if ($this->isCulledByFogOrOcclusion($entry, $eye, $fogFar)) {
                    continue;
                }
                $visible[$handle] = true;
            }
        }
    }

    /**
     * @param array{x:float,y:float,z:float,radius:float,unbounded:bool} $entry
     */
    private function isCulledByFogOrOcclusion(array $entry, Vec3 $eye, ?float $fogFar): bool
    {
        if ($entry['unbounded']) {
            return false; // unknown extent - never culled by distance or occlusion either
        }
        if ($fogFar !== null) {
            $dx = $entry['x'] - $eye->x;
            $dy = $entry['y'] - $eye->y;
            $dz = $entry['z'] - $eye->z;
            if (sqrt($dx * $dx + $dy * $dy + $dz * $dz) - $entry['radius'] > $fogFar) {
                return true;
            }
        }
        if ($this->occlusion !== null && $this->occlusion->occludes($entry['x'], $entry['y'], $entry['z'], $entry['radius'])) {
            return true;
        }
        return false;
    }

    /**
     * The real work beginFrame() memoizes for shadow casters: classify the
     * index against the sun's caster prism (reusing SpatialIndex::classify()
     * exactly like the camera - the method takes arbitrary planes), then
     * keep only entries not already in $visibleSet, that cast a shadow, and
     * that clear {@see $minShadowCasterRadius}. The fog cap never applies
     * here - a caster beyond the fog still shadows what is in front of it.
     */
    private function classifyCasters(?Vec3 $lightDir, float $casterOrthoSize, int $casterResolution): void
    {
        $this->casterPlanes = null;
        if ($lightDir === null || $this->visibleSet === null) {
            // No sun this frame, or nothing is being culled anyway (no
            // camera / NO_CULL) - there is no "off screen but shadow-worthy"
            // distinction to make.
            $this->shadowOnlySet = [];
            return;
        }

        $shadowCenter = $this->currentVolume?->cameraPosition;
        $planes = SunCasterVolume::planes($lightDir, $shadowCenter, $casterOrthoSize, $casterResolution);
        if ($planes === null) {
            $this->shadowOnlySet = [];
            return;
        }

        $this->casterPlanes = $planes;

        [$insideCells, $intersectedCells] = $this->index->classify($planes);
        // Written out for the many handles of a cell: no method call per handle. A handle is a caster
        // when it is not drawn in the main pass anyway (no extra shadow-only draw needed), is an entity or
        // chunk that casts, reaches the minimum radius, is not dormant - and, in a cell the volume only
        // cuts, reaches the volume.
        $visibleSet = $this->visibleSet;
        $entries = $this->index->entryMap();
        $minRadius = $this->minShadowCasterRadius;
        $world = $this->boundWorld;
        $checkDormant = $world !== null && $world->hasDormantEntities();
        $casters = [];
        foreach ([[$insideCells, false], [$intersectedCells, true]] as [$cells, $cut]) {
            foreach ($cells as $cellKey => $_) {
                foreach ($this->index->cellMembers($cellKey) as $handle => $_m) {
                    if (isset($visibleSet[$handle])) {
                        continue;
                    }
                    $e = $entries[$handle];
                    if (!$e['castsShadow'] || ($e['kind'] !== EntryKind::Entity && $e['kind'] !== EntryKind::Chunk)) {
                        continue;
                    }
                    if ($minRadius > 0.0 && !$e['unbounded'] && $e['radius'] < $minRadius) {
                        continue;
                    }
                    if ($cut) {
                        $x = $e['x'];
                        $y = $e['y'];
                        $z = $e['z'];
                        $r = $e['radius'];
                        foreach ($planes as $p) {
                            if ($p[0] * $x + $p[1] * $y + $p[2] * $z + $p[3] < -$r) {
                                continue 2;
                            }
                        }
                    }
                    if ($checkDormant && $world->isDormant($handle)) {
                        continue;
                    }
                    $casters[$handle] = true;
                }
            }
        }
        $this->shadowOnlySet = $casters;
    }
}
