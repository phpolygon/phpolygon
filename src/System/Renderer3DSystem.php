<?php

declare(strict_types=1);

namespace PHPolygon\System;

use PHPolygon\Component\AmbientLight;
use PHPolygon\Component\Camera3DComponent;
use PHPolygon\Component\DirectionalLight;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\PointLight;
use PHPolygon\Component\RectAreaLight;
use PHPolygon\Component\SpotLight;
use PHPolygon\Component\Transform3D;
use PHPolygon\Component\Wind;
use PHPolygon\Component\Weather;
use PHPolygon\ECS\AbstractSystem;
use PHPolygon\ECS\World;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Command\AddPointLight;
use PHPolygon\Rendering\Command\AddRectLight;
use PHPolygon\Rendering\Command\AddSpotLight;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\DrawMeshInstanced;
use PHPolygon\Rendering\Command\SetAmbientLight;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\Command\SetDirectionalLight;
use PHPolygon\Rendering\Command\SetFieldtracing;
use PHPolygon\Rendering\Command\SetGroundWetness;
use PHPolygon\Rendering\Command\SetSnowCover;
use PHPolygon\Rendering\Command\SetWaveAnimation;
use PHPolygon\Rendering\Command\SetWind;
use PHPolygon\Rendering\BatchBounds;
use PHPolygon\Rendering\Quality\FieldtracingMode;
use PHPolygon\Rendering\InstanceParams;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\MeshBounds;
use PHPolygon\Rendering\Command\SetPlanarMirror;
use PHPolygon\Rendering\Command\SetShader;
use PHPolygon\Rendering\Frustum;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\RenderLayers;
use PHPolygon\Rendering\Renderer3DInterface;
use PHPolygon\Rendering\Reflection\MirrorPlane;
use PHPolygon\Rendering\StaticChunks;
use PHPolygon\Rendering\TransparentDrawBatcher;
use PHPolygon\Rendering\TransparentDrawSorter;
use PHPolygon\Rendering\VioRenderer3D;
use PHPolygon\Runtime\PerfProfiler;
use PHPolygon\Visibility\VisibilityService;

/**
 * Default 3D renderer system.
 *
 * Collects lights, wave / snow / wetness state and emits {@see DrawMesh}
 * commands for every visible {@see MeshRenderer}. Which entities are
 * visible this frame comes from {@see \PHPolygon\Visibility\VisibilityService}
 * (resolved for $world via its forWorld() factory): beginFrameFrom() there
 * classifies its SpatialIndex against the current camera (deriving it, the
 * active fog and the primary directional light from this system's own
 * RenderCommandList and $world), and visibleEntities() replaces what used to
 * be a full MeshRenderer pool scan with a coarse spatial bin pre-cull
 * (removed together with that scan - see the visibility plan, Phase 2).
 * Only the screen-size LOD drop and exact bounding-sphere lookup for it stay
 * local to this system.
 *
 * Point/spot/rect light culling (Phase 3) and the per-entity shadow-only
 * casters this system adds beyond its own visible draws (see the
 * DrawMesh::$shadowOnly loop in renderCommands()) go through the SAME
 * VisibilityService instance - one cull spot, not six (see the visibility
 * plan's "Ist-Zustand": Renderer3DSystem, ParticleSystem, LightConeSystem,
 * FoliageInstanceSystem, GrassSystem and MotionView each used to compute
 * their own frustum).
 */
class Renderer3DSystem extends AbstractSystem
{
    /**
     * Hard cap on the number of PointLight commands emitted per frame.
     * Backend shaders only honour the first 4-8 anyway, so trimming here
     * avoids wasted command-list allocations and keeps the closest lights.
     */
    public const MAX_POINT_LIGHTS = 8;

    /**
     * Hard cap on the number of SpotLight commands emitted per frame.
     * Mirrors {@see MAX_POINT_LIGHTS}: backend shaders only honour the first
     * few, so trimming to the nearest spots keeps the closest beams.
     */
    public const MAX_SPOT_LIGHTS = 8;

    /** Rectangular area lights the mesh shader evaluates (the nearest ones). */
    public const MAX_RECT_LIGHTS = 4;

    /** Seconds the ground takes to dry from soaked once the rain stops. */
    public const float DRY_SECONDS = 150.0;

    /**
     * Merge runs of identical flat transparent draws (a glazed facade's panes)
     * into one instanced draw after the back-to-front sort, see
     * {@see TransparentDrawBatcher}. Off by default: the transparent draws stay
     * one per entity.
     */
    public bool $batchTransparentRuns = false;

    /** Transparent draws the last render() saved by {@see $batchTransparentRuns}. */
    public int $transparentDrawsSaved = 0;


    /**
     * Screen-size LOD. Beyond {@see $lodNearDistance}, an entity whose projected
     * size (world bounding radius / distance to camera) falls below
     * {@see $minScreenRatio} is skipped: a tiny far detail costs a full per-draw
     * FFI submit + uniform upload for no visible gain. Within the near distance
     * nothing is size-culled, so there is no pop-in where the player actually
     * stands; only the swarm of distant window / trim / prop / frond details
     * that bloat wide vistas drops out.
     *
     * Both are live-tunable without a rebuild so the FPS/pop sweet spot can be
     * dialled in: PHPOLYGON_LOD_RATIO (default 0.004) and PHPOLYGON_LOD_NEAR
     * (default 45). A larger ratio culls more aggressively (higher FPS, more
     * pop); a smaller near distance starts culling closer to the camera.
     * The defaults match the historical built-in behaviour (no surprise
     * culling) — set the env vars to opt into more aggressive distance LOD.
     */
    private const DEFAULT_LOD_NEAR  = 45.0;
    private const DEFAULT_LOD_RATIO = 0.004;

    private readonly float $lodNearDistance;
    private readonly float $minScreenRatio;

    /**
     * World matrix each entity was DRAWN with last frame (entity id => matrix),
     * rebuilt every frame from the draws that survived culling. A draw whose
     * matrix instance differs gets it as DrawMesh::$prevModelMatrix; identity is
     * enough because Transform3DSystem only replaces worldMatrix when the
     * transform changed. Entities not drawn last frame have no entry, so a mover
     * coming back into view never reports a stale, frames-old motion.
     *
     * @var array<int, Mat4>
     */
    private array $lastDrawnMatrix = [];

    /**
     * Batch movers too when the renderer writes no motion vectors, and give the
     * batches a real bound. PHPOLYGON_PERF_MOVER_BATCH=0 switches both off:
     * movers stay single draws and every batch is unbounded.
     */
    private readonly bool $moverBatchSwitch;

    /** A ray-traced pass is on: it collects single draws, not these batches. */
    private bool $rayTracedScene = false;

    /** Cascades sieve batched casters by size ({@see \PHPolygon\Rendering\Quality\ShadowCascades::$minCasterTexels}); single draws are not sieved. */
    private bool $casterSizeSieve = false;

    /**
     * Last bound per batch key: the mesh radius and matrices it was measured
     * from (the same Mat4 objects compare by identity), and the sphere.
     *
     * @var array<string, array{0: float, 1: array<int, Mat4>, 2: BatchBounds}>
     */
    private array $batchBoundsCache = [];

    /** Throttle counters for the env-gated [LIGHTS]/[DRAWS] debug dumps. */
    private int $lightDebugFrame = 0;
    private int $drawDebugFrame = 0;

    private float $wavePhase = 0.0;
    private float $snowCover = 0.0;

    /** @var ?float explicit wave amplitude (null = derived from wind and storm) */
    private ?float $waveAmplitudeOverride = null;
    /** @var ?float explicit wave frequency (null = derived from wind and storm) */
    private ?float $waveFrequencyOverride = null;
    /** Seconds the wave amplitude and frequency take to follow their target (0 = at once). */
    private float $waveInertia = 0.0;
    private bool $singleWaveClock = false;
    private ?float $waveAmplitudeNow = null;
    private ?float $waveFrequencyNow = null;
    private float $lastUpdateDt = 0.0;

    /**
     * Drive the wave animation of vertex-animated materials (SetWaveAnimation) from the game: an explicit amplitude
     * and frequency in place of the wind-and-storm formula (null keeps the formula for that value).
     */
    public function setWaveState(?float $amplitude, ?float $frequency): void
    {
        $this->waveAmplitudeOverride = $amplitude;
        $this->waveFrequencyOverride = $frequency;
    }

    /**
     * Seconds the amplitude and frequency take to follow a change of their target (exponential, per update tick), so
     * wind gusts do not pulse the wave height. 0 (default) = they follow at once.
     */
    public function setWaveInertia(float $seconds): void
    {
        $this->waveInertia = max(0.0, $seconds);
    }

    /**
     * true: the waves run on the engine's animation clock alone (u_time), so a paused, slowed or pinned clock stops or
     * slows the water and reduced motion applies. false (default): u_time plus a clock of this system that counts the
     * update steps, which is twice the speed and does not stop with the animation clock.
     */
    public function setWaveClockFollowsAnimation(bool $on): void
    {
        $this->singleWaveClock = $on;
    }

    /**
     * Fieldtracing tier to emit each frame as a {@see SetFieldtracing} command,
     * or null to emit nothing (the backend then uses its own settings-derived
     * tier). The Engine keeps this in sync with GraphicsSettings::$fieldtracing.
     */
    private ?FieldtracingMode $fieldtracingMode = null;

    /** Set the Fieldtracing tier emitted each frame; null disables emission. */
    public function setFieldtracingMode(?FieldtracingMode $mode): void
    {
        $this->fieldtracingMode = $mode;
    }

    /** Local lights per kind that may burn (0 = the system's own limit), see GraphicsSettings::$pointLightBudget. */
    private int $pointLightBudget = 0;
    private int $spotLightBudget = 0;
    private int $rectLightBudget = 0;

    /** @var array<string, array<int|string, true>> entity ids the budget kept last frame, per kind */
    private array $budgetKept = [];

    /** What the system takes from the player's graphics settings (the Engine calls this on start and on every change). */
    public function applyGraphicsSettings(\PHPolygon\Rendering\GraphicsSettings $settings): void
    {
        $this->setFieldtracingMode($settings->fieldtracing);
        $this->rayTracedScene = $settings->rayTracedShadows || $settings->rayTracedReflections
            || $settings->rayTracedProbes || $settings->rayTracedGi;
        $sieve = $settings->shadowCascades->minCasterTexels;
        $this->casterSizeSieve = $sieve !== [] && max($sieve) > 0.0;
        $this->setLightBudget($settings->pointLightBudget, $settings->spotLightBudget, $settings->rectLightBudget);
    }

    /** Set the per-kind budget of emitted local lights; 0 keeps a kind at its own limit. */
    public function setLightBudget(int $point, int $spot, int $rect): void
    {
        $this->pointLightBudget = max(0, $point);
        $this->spotLightBudget = max(0, $spot);
        $this->rectLightBudget = max(0, $rect);
        $this->budgetKept = [];
    }

    /**
     * Keep the best lights of one kind: the system's own $limit, or the smaller $budget
     * when one is set (nearest first, a light that is in keeps its slot at the border,
     * see LocalLightBudget). Rows are keyed by entity id, rank first.
     *
     * @template T of array{0: array{0: float, 1: float}}
     * @param array<int, T> $candidates
     * @return list<T>
     */
    private function limitLights(string $kind, array $candidates, int $limit, int $budget): array
    {
        if ($budget <= 0) {
            unset($this->budgetKept[$kind]);
            $rows = array_values($candidates);
            if (count($rows) > $limit) {
                usort($rows, self::byRank(...));
                $rows = array_slice($rows, 0, $limit);
            }
            return $rows;
        }
        $ranks = [];
        foreach ($candidates as $id => $row) {
            $ranks[$id] = $row[0];
        }
        $kept = \PHPolygon\Rendering\Lighting\LocalLightBudget::select($ranks, min($limit, $budget), $this->budgetKept[$kind] ?? []);
        $this->budgetKept[$kind] = $kept;
        $rows = array_values(array_intersect_key($candidates, $kept));
        if (count($rows) < count($candidates)) {
            usort($rows, self::byRank(...));
        }
        return $rows;
    }

    /**
     * @param array{0: array{0: float, 1: float}} $a
     * @param array{0: array{0: float, 1: float}} $b
     */
    private static function byRank(array $a, array $b): int
    {
        return ($a[0][0] <=> $b[0][0]) ?: ($a[0][1] <=> $b[0][1]);
    }

    public function __construct(
        private readonly Renderer3DInterface $renderer,
        private readonly RenderCommandList $commandList,
    ) {
        $ratio = getenv('PHPOLYGON_LOD_RATIO');
        $this->minScreenRatio = ($ratio !== false && is_numeric($ratio))
            ? (float) $ratio : self::DEFAULT_LOD_RATIO;
        $near = getenv('PHPOLYGON_LOD_NEAR');
        $this->lodNearDistance = ($near !== false && is_numeric($near))
            ? (float) $near : self::DEFAULT_LOD_NEAR;
        $this->moverBatchSwitch = getenv('PHPOLYGON_PERF_MOVER_BATCH') !== '0';
    }

    /**
     * Drop the per-entity draw-matrix cache on World::clear(). After clear()
     * the entity id counter restarts from 0, so the next createEntity()
     * reuses the same ids; without resetting $lastDrawnMatrix a fresh entity
     * would inherit the previous occupant's matrix as fake motion. The
     * VisibilityService's own SpatialIndex is cleaned up independently, via
     * the Transform3D/MeshRenderer detach notifications World::clear()
     * fires for every entity it destroys - see VisibilityService::bindToWorld().
     */
    public function onWorldClear(World $world): void
    {
        $this->lastDrawnMatrix = [];
        $this->batchBoundsCache = [];
        StaticChunks::existing($world)?->clear();
    }

    public function update(World $world, float $dt): void
    {
        $this->wavePhase += $dt;
        $this->lastUpdateDt = $dt;

        // Ground wetness: soaks at once with the rain, dries over DRY_SECONDS after it.
        foreach ($world->query(Weather::class) as $entity) {
            $weather = $entity->get(Weather::class);
            // Scripted weather ($forced): the game owns groundWetness and snowCover.
            if (!$weather->forced) {
                $target = min(1.0, $weather->rainIntensity * 1.2 + $weather->stormIntensity * 0.4);
                $weather->groundWetness = $target >= $weather->groundWetness
                    ? $target
                    : max($target, $weather->groundWetness - $dt / self::DRY_SECONDS);
            }
            break;
        }

        // Gradual snow accumulation / melting
        foreach ($world->query(Weather::class) as $entity) {
            $weather = $entity->get(Weather::class);
            if ($weather->forced) {
                $this->snowCover = $weather->snowCover;
            } elseif ($weather->snowIntensity > 0.1 && $weather->temperature < 2.0) {
                $weather->snowCover = min(1.0, $weather->snowCover + $weather->snowIntensity * 0.008 * $dt);
            } else {
                $meltRate = $weather->temperature > 5.0 ? 0.006 : 0.003;
                $weather->snowCover = max(0.0, $weather->snowCover - $meltRate * $dt);
            }
            $this->snowCover = $weather->snowCover;
            break;
        }
    }

    public function render(World $world): void
    {
        // Build the draw command list (ECS iteration + frustum cull) ...
        PerfProfiler::begin('render3d.build_commands');
        try {
            $this->renderCommands($world);
            // The game's last word: late hooks run after everything the engine emitted (see RenderCommandList::addLateHook()).
            $this->commandList->runLateHooks($world);
            // One back-to-front order for EVERY transparent draw of the frame -
            // this system's meshes and whatever particles / instanced batches
            // other systems appended - keyed by the camera the list renders with.
            TransparentDrawSorter::sortList($this->commandList);
            $this->transparentDrawsSaved = $this->batchTransparentRuns
                ? TransparentDrawBatcher::batchList($this->commandList)
                : 0;
        } finally {
            PerfProfiler::end();
        }
        // A dry run (see beginDryRun()) keeps the built list for finishDryRun().
        if ($this->dryRun) {
            return;
        }
        // ... then submit it to the GPU. Splitting these two spans separates
        // the CPU command-build cost from the per-draw submit/shadow-pass cost
        // (which previously hid inside 'build_commands' and masked the real
        // hot path — the per-surviving-draw uniform uploads in VioRenderer3D).
        PerfProfiler::begin('render3d.vio_submit');
        try {
            $this->renderer->render($this->commandList);
        } finally {
            PerfProfiler::begin('render3d.submit.clear');
            $this->commandList->clear();
            PerfProfiler::end();
            PerfProfiler::end();
        }
    }

    /**
     * Start a dry run: until {@see finishDryRun()}, render() builds the frame's command list (and with it the
     * visibility structure of the scene) but neither submits nor clears it. Meant for
     * {@see \PHPolygon\Engine::warmFirstFrame()}: run the world's render phase once, then hand the list to the
     * renderer's dry-run frame.
     */
    public function beginDryRun(): void
    {
        $this->dryRun = true;
    }

    /**
     * End the dry run and let the renderer warm itself with the list the render phase built
     * ({@see VioRenderer3D::warmScene()}: shadow pass, uploads). The list is cleared either way.
     *
     * @return bool whether a renderer took the frame (false: another renderer, nothing built, or the renderer had to refuse)
     */
    public function finishDryRun(): bool
    {
        $this->dryRun = false;
        try {
            return $this->renderer instanceof VioRenderer3D && $this->renderer->warmScene($this->commandList);
        } finally {
            $this->commandList->clear();
        }
    }

    private bool $dryRun = false;

    private function renderCommands(World $world): void
    {
        // Lights — ambient (global), then directional + point, in sync with draws.
        foreach ($world->query(AmbientLight::class) as $entity) {
            $light = $entity->get(AmbientLight::class);
            $this->commandList->add(new SetAmbientLight($light->color, $light->intensity));
        }
        foreach ($world->query(DirectionalLight::class, Transform3D::class) as $entity) {
            $light = $entity->get(DirectionalLight::class);
            $this->commandList->add(new SetDirectionalLight(
                $light->direction,
                $light->color,
                $light->intensity,
                $light->volumetricScale,
            ));
        }
        // The camera this frame renders with: the SetCamera Camera3DSystem
        // pushed (inverse view - eye offset and render interpolation included).
        // Falls back to the active camera entity when no SetCamera is queued.
        $cameraPos = $this->cameraPosition($world);

        // The single answer to "what is visible this frame" - see the class
        // docblock. Derives the camera (and fog/directional light for the
        // shadow-caster set below) from $this->commandList itself, so it no
        // longer matters whether Camera3DSystem, another Phase-3 consumer
        // (GrassSystem, FoliageInstanceSystem, LightConeSystem, ParticleSystem)
        // or this system calls it first this frame - repeating the same
        // inputs is a cheap memo hit, not a second classification.
        PerfProfiler::begin('render3d.visibility');
        $visibility = VisibilityService::forWorld($world);
        try {
            $visibility->beginFrameFrom($world, $this->commandList);
        } finally {
            PerfProfiler::end();
        }

        // Point lights by effect, not by camera distance alone: a light whose
        // influence sphere (position, radius) lies completely outside the view
        // frustum lights no visible surface and takes no slot. The rest rank by
        // the distance from the camera to the light's sphere (0 inside it), then
        // by the distance to its centre, and the first MAX_POINT_LIGHTS are
        // emitted (the shaders honour only a few). A lamp lighting the wall the
        // camera looks at keeps its slot even when the camera stands outside its
        // radius - the reason the former camera-radius cull was dropped. The
        // frustum test itself now goes through VisibilityService::testSphere()
        // instead of this system's own Frustum::planes() - one cull spot, and
        // it already honours PHPOLYGON_NO_CULL.
        $candidates = [];
        foreach ($world->query(PointLight::class, Transform3D::class) as $entity) {
            $light = $entity->get(PointLight::class);
            // Skip lights dimmed to (near) nothing - e.g. decorative lights
            // switched off in daylight. Keeps them from consuming a slot in the
            // per-frame point-light budget where they'd contribute no visible
            // light anyway.
            if ($light->intensity <= 0.001) {
                continue;
            }
            $pos = $entity->get(Transform3D::class)->getWorldPosition();
            $rank = self::rankLight($pos, $light->radius, $cameraPos, $visibility);
            if ($rank === null) {
                continue;
            }
            $candidates[$entity->id] = [$rank, $pos, $light];
        }

        // A renderer with the world light grid reads every light per cell and takes
        // up to its own limit; the others honour MAX_POINT_LIGHTS.
        $rendererLimit = method_exists($this->renderer, 'maxPointLights') ? $this->renderer->maxPointLights() : null;
        $limit = is_int($rendererLimit) ? max(self::MAX_POINT_LIGHTS, $rendererLimit) : self::MAX_POINT_LIGHTS;
        $candidates = $this->limitLights('point', $candidates, $limit, $this->pointLightBudget);

        foreach ($candidates as [$distSq, $pos, $light]) {
            $this->commandList->add(new AddPointLight(
                $pos,
                $light->color,
                $light->intensity,
                $light->radius,
                $light->castsShadow,
                $light->shadowPriority,
                $light->shadowResolution,
            ));
        }

        if (\getenv('PHPOLYGON_LIGHT_DEBUG') === '1') {
            if ($this->lightDebugFrame++ % 60 === 0) {
                $msg = '[LIGHTS] emitted=' . count($candidates);
                foreach ($candidates as [$d, $p, $l]) {
                    $msg .= \sprintf(' (%.0f,%.0f,%.0f i=%.1f r=%.0f)', $p->x, $p->y, $p->z, $l->intensity, $l->radius);
                }
                \fwrite(\STDERR, $msg . "\n");
            }
        }

        // Spot lights - the same selection as point lights, with the range as
        // the influence radius: skip dimmed lights, drop beams whose range
        // sphere misses the frustum, keep the best MAX_SPOT_LIGHTS. Position
        // comes from the entity's Transform3D; the beam direction comes from
        // the SpotLight component itself.
        $spotCandidates = [];
        foreach ($world->query(SpotLight::class, Transform3D::class) as $entity) {
            $light = $entity->get(SpotLight::class);
            if ($light->intensity <= 0.001) {
                continue;
            }
            $pos = $entity->get(Transform3D::class)->getWorldPosition();
            $rank = self::rankLight($pos, $light->range, $cameraPos, $visibility);
            if ($rank === null) {
                continue;
            }
            $spotCandidates[$entity->id] = [$rank, $pos, $light];
        }

        $spotCandidates = $this->limitLights('spot', $spotCandidates, self::MAX_SPOT_LIGHTS, $this->spotLightBudget);

        foreach ($spotCandidates as [$distSq, $pos, $light]) {
            $this->commandList->add(new AddSpotLight(
                $pos,
                $light->direction,
                $light->color,
                $light->intensity,
                $light->range,
                $light->angle,
                $light->penumbra,
                $light->castsShadow,
            ));
        }

        // Rectangular area lights: the rectangle in the local XZ plane, emitting
        // along local -Y, turned by the world matrix; the nearest MAX_RECT_LIGHTS.
        $rectCandidates = [];
        foreach ($world->query(RectAreaLight::class, Transform3D::class) as $entity) {
            $light = $entity->get(RectAreaLight::class);
            if ($light->intensity <= 0.001 || $light->width <= 0.0 || $light->depth <= 0.0) {
                continue;
            }
            $m = $entity->get(Transform3D::class)->getWorldMatrix();
            $pos = $m->getTranslation();
            $rank = self::rankLight($pos, $light->range, $cameraPos, $visibility);
            if ($rank === null) {
                continue;
            }
            $rectCandidates[$entity->id] = [$rank, $pos, $m, $light];
        }
        $rectCandidates = $this->limitLights('rect', $rectCandidates, self::MAX_RECT_LIGHTS, $this->rectLightBudget);
        foreach ($rectCandidates as [, $pos, $m, $light]) {
            $this->commandList->add(new AddRectLight(
                $pos,
                $m->transformDirection(new Vec3(1.0, 0.0, 0.0))->normalize()->mul($light->width * 0.5),
                $m->transformDirection(new Vec3(0.0, 0.0, 1.0))->normalize()->mul($light->depth * 0.5),
                $light->color,
                $light->intensity,
                $light->range,
            ));
        }

        // Wave animation driven by wind + weather; ground wetness from rain.
        $windIntensity = 0.5;
        $stormIntensity = 0.0;
        $rainWetness = 0.0;
        $raining = 0.0;
        $dryBelowY = null;
        $wallWetness = 0.0;
        foreach ($world->query(Wind::class) as $entity) {
            $wind = $entity->get(Wind::class);
            $windIntensity = $wind->intensity;
            // The scene's wind (gusts and storm from WindSystem) drives cloth and
            // foliage sway in the vertex shader. Without a Wind component the
            // renderer keeps its calm-air default.
            $this->commandList->add(new SetWind(
                direction: $wind->direction,
                intensity: $wind->intensity,
                foliageMotion: $wind->foliageMotion,
                foliageFadeStart: $wind->foliageFadeStart,
                foliageFadeEnd: $wind->foliageFadeEnd,
            ));
            break;
        }
        foreach ($world->query(Weather::class) as $entity) {
            $weather = $entity->get(Weather::class);
            $stormIntensity = $weather->stormIntensity;
            // Rain soaks the ground faster than it evaporates. A bit of
            // surface moisture lingers after storms so sand doesn't snap dry.
            // Scripted weather ($forced): exactly the wetness the game set, not the rain-derived minimum.
            $rainWetness = $weather->forced
                ? max(0.0, min(1.0, $weather->groundWetness))
                : max($weather->groundWetness, min(1.0, $weather->rainIntensity * 1.2 + $weather->stormIntensity * 0.4));
            $raining = $weather->rainIntensity;
            $dryBelowY = $weather->dryBelowY;
            $wallWetness = max(0.0, min(1.0, $weather->wallWetness));
            break;
        }
        $waveAmp  = $this->waveAmplitudeOverride ?? 0.1 + $windIntensity * 0.25 + $stormIntensity * 0.35;
        $waveFreq = $this->waveFrequencyOverride ?? 0.4 + $windIntensity * 0.15 + $stormIntensity * 0.15;
        if ($this->waveInertia > 0.0 && $this->waveAmplitudeNow !== null && $this->waveFrequencyNow !== null) {
            $k = 1.0 - exp(-$this->lastUpdateDt / $this->waveInertia);
            $waveAmp = $this->waveAmplitudeNow + ($waveAmp - $this->waveAmplitudeNow) * $k;
            $waveFreq = $this->waveFrequencyNow + ($waveFreq - $this->waveFrequencyNow) * $k;
        }
        $this->waveAmplitudeNow = $waveAmp;
        $this->waveFrequencyNow = $waveFreq;
        foreach ($world->query(\PHPolygon\Component\Season::class) as $entity) {
            $season = $entity->get(\PHPolygon\Component\Season::class);
            if ($season->gradeTint !== null) {
                $this->commandList->add(new \PHPolygon\Rendering\Command\SetSeasonGrade($season->gradeTint, $season->gradeDesaturation));
            }
            break;
        }
        $this->commandList->add(new SetSnowCover($this->snowCover));
        $this->commandList->add(new SetGroundWetness($rainWetness, $raining, $dryBelowY, $wallWetness));
        foreach ($world->query(Weather::class) as $entity) {
            $weather = $entity->get(Weather::class);
            $windDir = new Vec3(1.0, 0.0, 0.0);
            foreach ($world->query(Wind::class) as $windEntity) {
                $windDir = $windEntity->get(Wind::class)->direction;
                break;
            }
            $this->commandList->add(new \PHPolygon\Rendering\Command\SetSandstorm(
                $weather->sandstormIntensity,
                $weather->sandstormColor ?? new \PHPolygon\Rendering\Color(0.62, 0.48, 0.30),
                $windDir,
            ));
            break;
        }
        $this->commandList->add(new SetWaveAnimation(
            enabled: true,
            amplitude: $waveAmp,
            frequency: $waveFreq,
            phase: $this->singleWaveClock ? 0.0 : $this->wavePhase,
        ));

        // Fieldtracing (SDF global illumination): emit the configured tier so the
        // backend applies it for this frame. Opt-in — only emitted once a mode
        // has been set (the Engine pushes GraphicsSettings::$fieldtracing here on
        // settings change). When unset, no command is emitted and the backend
        // falls back to its own settings-derived tier (renderer is authority).
        if ($this->fieldtracingMode !== null) {
            $this->commandList->add(new SetFieldtracing($this->fieldtracingMode));
        }

        // Transparent draws are buffered and emitted after the opaque set; the
        // back-to-front order of ALL transparent draws of the frame (these and
        // other systems' particles / instanced batches) is set afterwards by
        // TransparentDrawSorter in render().
        /** @var list<DrawMesh> $transparentDraws */
        $transparentDraws = [];
        /** @var array<string, array{0: MeshRenderer, 1: list<Mat4>}> $batches */
        $batches = [];
        $drawnOpaque = 0;
        $lastDrawn = $this->lastDrawnMatrix;
        $drawnNow = [];
        // Batches may carry a measured bound unless the shadow pass would then
        // sieve them by size, or a shader override moves vertices unseen.
        $override = $this->commandList->lastOfType(SetShader::class);
        $boundBatches = $this->moverBatchSwitch && !$this->casterSizeSieve
            && (!$override instanceof SetShader || in_array($override->shaderId ?? 'default', ['default', 'unlit', 'normals', 'depth'], true));
        // Movers join a batch only when nothing needs them single: no motion
        // vectors, no ray-traced scene, and a bound to keep the batch cullable.
        $batchMovers = $boundBatches && !$this->rayTracedScene
            && method_exists($this->renderer, 'writesMotionVectors') && !$this->renderer->writesMotionVectors();
        /** @var array<string, bool> $displaces */
        $displaces = [];

        /** @var array<int, Transform3D> $transforms */
        $transforms = $world->componentPool(Transform3D::class);
        /** @var array<int, MeshRenderer> $meshes */
        $meshes = $world->componentPool(MeshRenderer::class);
        // The index entry of every visible entity carries its world sphere (MeshBounds::worldSphere of the
        // matrix the entry was registered with), so the screen-size LOD below needs no sphere derivation.
        $lodCamera = $visibility->frame() !== null ? $cameraPos : null;
        $lodNearSq = $this->lodNearDistance * $this->lodNearDistance;
        $lodRatioSq = $this->minScreenRatio * $this->minScreenRatio;
        foreach ($visibility->visibleEntries() as $entityId => $entry) {
            $mesh = $meshes[$entityId] ?? null;
            $transform = $transforms[$entityId] ?? null;
            if ($mesh === null || $transform === null) {
                // Detached between beginFrame() and here - shouldn't happen
                // within one synchronous render() call, guarded anyway.
                continue;
            }

            // Transform3DSystem refreshed worldMatrix earlier in the frame;
            // reusing it here saves two redundant Mat4::trs() rebuilds per
            // entity per frame — the dominant CPU win at scenes with
            // thousands of static entities.
            $matrix = $transform->worldMatrix;

            // VisibilityService already decided frustum membership. Screen-size
            // LOD is a separate concern it does not apply: a tiny distant
            // detail can still be inside the frustum and need dropping here.
            // $screenLod is false exactly when there is no camera this frame or
            // PHPOLYGON_NO_CULL=1 is set. An unbounded entry (mesh not registered
            // yet) has no sphere and is never size-culled.
            if ($lodCamera !== null) {
                if ($entry['unbounded']) {
                    // No sphere in the index yet (the mesh was registered after the entity): derive it here,
                    // so the entity is size-culled as soon as its mesh is known.
                    $local = MeshBounds::localSphere($mesh->meshId);
                    if ($local === null) {
                        $entry = null;
                    } else {
                        $center = $matrix->transformPoint(new Vec3($local['cx'], $local['cy'], $local['cz']));
                        $entry['x'] = $center->x;
                        $entry['y'] = $center->y;
                        $entry['z'] = $center->z;
                        $entry['radius'] = $local['radius'] * MeshBounds::maxAxisScale($matrix);
                    }
                }
            }
            if ($lodCamera !== null && $entry !== null) {
                // World radius carries the parents' scale (the entry was built from the
                // world matrix), so a child of a scaled parent is not culled with its
                // unscaled radius.
                $cdx = $entry['x'] - $lodCamera->x;
                $cdy = $entry['y'] - $lodCamera->y;
                $cdz = $entry['z'] - $lodCamera->z;
                $camDistSq = $cdx * $cdx + $cdy * $cdy + $cdz * $cdz;
                if ($camDistSq > $lodNearSq && $entry['radius'] * $entry['radius'] < $lodRatioSq * $camDistSq) {
                    continue;
                }
            }

            // Hidden from the main camera (a first-person body): a shadow-only
            // draw, so the camera passes skip it while the shadow pass casts it
            // and mirrors / the water reflection still see it. Single, unbatched.
            if ($mesh->hiddenFromMainCamera) {
                $this->commandList->add(new DrawMesh(
                    $mesh->meshId,
                    $mesh->materialId,
                    $matrix,
                    castShadows: $mesh->castShadows,
                    params: $mesh->shaderParams,
                    shadowOnly: true,
                    layers: $mesh->renderLayers,
                ));
                continue;
            }

            $material = MaterialRegistry::get($mesh->materialId);
            $isTransparent = $material !== null && $material->alpha < 1.0;
            $prev = $lastDrawn[$entityId] ?? null;
            $drawnNow[$entityId] = $matrix;

            // Batchable draws wait until culling is through: what survived of
            // one mesh + material becomes one draw below. A mover needs its own
            // draw for the motion vector; without motion vectors the movers of
            // one kind share a batch of their own, so the resting batch keeps
            // its content (and what the renderer cached for it).
            $moved = $prev !== null && $prev !== $matrix;
            if ($mesh->batchable && !$isTransparent && !$mesh->excludeFromGbuffer
                && $mesh->renderLayers === RenderLayers::WORLD
                && (!$moved || ($batchMovers
                    // A displaced or dappled caster is not drawn the same from a batch.
                    && !($displaces[$mesh->materialId] ??= BatchBounds::materialDisplacesVertices($mesh->materialId))
                    && ($material === null || $material->shadowDapple <= 0.0)
                    && BatchBounds::meshRadius($mesh->meshId) !== null))) {
                $key = $mesh->meshId . '|' . $mesh->materialId . '|' . ($mesh->castShadows ? '1' : '0') . ($moved ? '|moved' : '');
                $batches[$key][0] = $mesh;
                $batches[$key][1][] = $matrix;
                if ($mesh->shaderParams !== null) {
                    $batches[$key][2][count($batches[$key][1]) - 1] = $mesh->shaderParams;
                }
                continue;
            }

            $draw = new DrawMesh(
                $mesh->meshId,
                $mesh->materialId,
                $matrix,
                $mesh->excludeFromGbuffer,
                $prev !== $matrix ? $prev : null,
                $mesh->castShadows,
                $mesh->shaderParams,
                layers: $mesh->renderLayers,
            );

            if ($isTransparent) {
                $transparentDraws[] = $draw;
            } else {
                $this->commandList->add($draw);
                $drawnOpaque++;
            }
        }

        $this->lastDrawnMatrix = $drawnNow;

        // Static chunks (see StaticChunks): the cached records of every chunk the visibility
        // service found in view, culled and LOD-tested as one unit. Nothing runs without chunks.
        $chunks = StaticChunks::existing($world);
        if ($chunks !== null) {
            foreach ($visibility->visibleChunks() as $chunkHandle) {
                if ($lodCamera !== null && $chunks->lodDrops($chunkHandle, $lodCamera, $this->lodNearDistance, $this->minScreenRatio)) {
                    continue;
                }
                foreach ($chunks->commands($chunkHandle) as $chunkCommand) {
                    $this->commandList->add($chunkCommand);
                }
                foreach ($chunks->batches($chunkHandle) as $batchKey => $chunkBatch) {
                    if (!isset($batches[$batchKey])) {
                        $batches[$batchKey] = $chunkBatch;
                    } else {
                        array_push($batches[$batchKey][1], ...$chunkBatch[1]);
                    }
                }
            }
        }

        // Shadow casters outside the view but inside the sun's caster volume
        // (VisibilityService::shadowOnlyEntities() - Phase 3's shadow-
        // correctness fix: these entities never got a draw command at all
        // before, so VioRenderer3D's collectShadowDraws() - which reads the
        // full, unfiltered command list, not the camera-culled one - could
        // never find them). Always single, unbatched draws: this set is
        // usually small, and never merging it with $batches means a
        // shadow-only instance can never end up inside a visible batch's
        // DrawMeshInstanced (which has no shadowOnly flag of its own). Not
        // tracked in $drawnNow/$lastDrawnMatrix: the shadow pass reads only
        // modelMatrix, never prevModelMatrix, so there is nothing for the
        // next frame's motion-vector bookkeeping to reuse here.
        foreach ($visibility->shadowOnlyEntities() as $entityId) {
            $mesh = $meshes[$entityId] ?? null;
            $transform = $transforms[$entityId] ?? null;
            if ($mesh === null || $transform === null) {
                continue;
            }
            $this->commandList->add(new DrawMesh(
                $mesh->meshId,
                $mesh->materialId,
                $transform->worldMatrix,
                castShadows: true,
                shadowOnly: true,
                layers: $mesh->renderLayers,
            ));
        }

        if ($chunks !== null) {
            foreach ($visibility->shadowOnlyChunks() as $chunkHandle) {
                foreach ($chunks->shadowCommands($chunkHandle) as $chunkCommand) {
                    $this->commandList->add($chunkCommand);
                }
            }
        }

        // A planar mirror shows what lies behind the camera, which the camera's own
        // cull dropped before any command existed: add the entities that the
        // mirror's frustum sees and neither the camera nor the sun draws, as
        // shadow-only draws without shadow (the camera passes skip them, the
        // mirror pass takes them). Nothing happens without a SetPlanarMirror.
        $mirror = $this->commandList->lastOfType(SetPlanarMirror::class);
        $camera = $mirror instanceof SetPlanarMirror ? $this->commandList->lastOfType(SetCamera::class) : null;
        if ($mirror instanceof SetPlanarMirror && $camera instanceof SetCamera) {
            $mirroredView = MirrorPlane::mirroredView($camera->viewMatrix, $mirror->center, $mirror->normal);
            $mirrorProjection = MirrorPlane::obliqueProjection($camera->projectionMatrix, $mirroredView, $mirror->center, $mirror->normal, $mirror->clipBias);
            $mirrorPlanes = Frustum::planes($mirrorProjection, $mirroredView);
            if ($chunks !== null) {
                foreach ($visibility->chunksInVolume($mirrorPlanes) as $chunkHandle) {
                    foreach ($chunks->mirrorCommands($chunkHandle, $mirror->layerMask) as $chunkCommand) {
                        $this->commandList->add($chunkCommand);
                    }
                }
            }
            foreach ($visibility->entitiesInVolume($mirrorPlanes) as $entityId) {
                $mesh = $meshes[$entityId] ?? null;
                $transform = $transforms[$entityId] ?? null;
                if ($mesh === null || $transform === null || $mesh->hiddenFromMainCamera || ($mesh->renderLayers & $mirror->layerMask) === 0) {
                    continue;
                }
                $this->commandList->add(new DrawMesh(
                    $mesh->meshId,
                    $mesh->materialId,
                    $transform->worldMatrix,
                    castShadows: false,
                    params: $mesh->shaderParams,
                    shadowOnly: true,
                    layers: $mesh->renderLayers,
                ));
            }
        }

        foreach ($batches as $key => $batch) {
            [$mesh, $matrices] = $batch;
            // Measured before the instance params go into the matrices.
            $bounds = $boundBatches && count($matrices) > 1
                ? $this->batchBounds($key, $mesh->meshId, $mesh->materialId, $matrices)
                : BatchBounds::unbounded();
            $params = $batch[2] ?? [];
            if ($params !== [] && count($matrices) > 1) {
                foreach ($params as $i => $p) {
                    $matrices[$i] = InstanceParams::matrix($matrices[$i], $p[0], $p[1], $p[2]);
                }
            }
            $this->commandList->add(count($matrices) === 1
                ? new DrawMesh($mesh->meshId, $mesh->materialId, $matrices[0], castShadows: $mesh->castShadows, params: $params[0] ?? null)
                // The camera test passed per instance above; the bound is for
                // the shadow passes (cascades, lamps). Never static: nothing
                // about the batch is cached as unchanged.
                : new DrawMeshInstanced($mesh->meshId, $mesh->materialId, $matrices, castShadows: $mesh->castShadows, bounds: $bounds));
            $drawnOpaque += count($matrices);
        }

        foreach ($transparentDraws as $draw) {
            $this->commandList->add($draw);
        }

        if (\getenv('PHPOLYGON_DRAW_DEBUG') === '1') {
            if ($this->drawDebugFrame++ % 60 === 0) {
                \fwrite(\STDERR, \sprintf(
                    "[DRAWS] mesh=%d (opaque=%d transparent=%d)\n",
                    $drawnOpaque + count($transparentDraws),
                    $drawnOpaque,
                    count($transparentDraws),
                ));
            }
        }
        // Submission + clear moved to render() so the GPU-submit cost is timed
        // under its own 'render3d.vio_submit' span, separate from this build pass.
    }

    /**
     * The sphere around every instance of a batch, or unbounded when none can
     * be measured (unknown mesh, a material that displaces vertices).
     *
     * @param array<int, Mat4> $matrices
     */
    private function batchBounds(string $key, string $meshId, string $materialId, array $matrices): BatchBounds
    {
        $radius = BatchBounds::meshRadius($meshId);
        if ($radius === null || BatchBounds::materialDisplacesVertices($materialId)) {
            return BatchBounds::unbounded();
        }
        $hit = $this->batchBoundsCache[$key] ?? null;
        if ($hit !== null && $hit[0] === $radius && $hit[1] === $matrices) {
            return $hit[2];
        }
        $sphere = BatchBounds::sphereOfMatrices($matrices, $radius);
        $bounds = $sphere === null ? BatchBounds::unbounded() : new BatchBounds($sphere[0], $sphere[1], $sphere[2], $sphere[3]);
        $this->batchBoundsCache[$key] = [$radius, $matrices, $bounds];

        return $bounds;
    }

    /**
     * World position of the camera the list renders with: the inverse view of
     * the last queued SetCamera (eye offset and interpolation included), else
     * the active camera entity (with its eye offset), else the first camera.
     */
    private function cameraPosition(World $world): ?Vec3
    {
        $camera = $this->commandList->lastOfType(SetCamera::class);
        if ($camera !== null) {
            return $camera->viewMatrix->inverse()->getTranslation();
        }
        $fallback = null;
        foreach ($world->query(Camera3DComponent::class, Transform3D::class) as $entity) {
            $position = $entity->get(Transform3D::class)->getWorldPosition();
            $component = $entity->get(Camera3DComponent::class);
            if ($component->active) {
                return $position->add($component->eyeOffset);
            }
            $fallback ??= $position;
        }
        return $fallback;
    }

    /**
     * Rank of a light with influence radius $radius at $pos, or null when its
     * influence sphere lies completely outside the view (it lights nothing
     * visible) - via VisibilityService::testSphere(), the same cull spot
     * Renderer3DSystem's own entity draws use, instead of a locally held
     * plane array (also honours PHPOLYGON_NO_CULL for free). Rank = [distance
     * from the camera to the sphere (0 inside), distance to the centre];
     * smaller ranks first.
     *
     * @return array{0: float, 1: float}|null
     */
    private static function rankLight(Vec3 $pos, float $radius, ?Vec3 $cameraPos, VisibilityService $visibility): ?array
    {
        $r = max(0.0, $radius);
        if (!$visibility->testSphere($pos->x, $pos->y, $pos->z, $r)) {
            return null;
        }
        if ($cameraPos === null) {
            return [0.0, 0.0];
        }
        $dx = $pos->x - $cameraPos->x;
        $dy = $pos->y - $cameraPos->y;
        $dz = $pos->z - $cameraPos->z;
        $dist = sqrt($dx * $dx + $dy * $dy + $dz * $dz);
        return [max(0.0, $dist - $r), $dist];
    }
}
