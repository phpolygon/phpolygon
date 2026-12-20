<?php

declare(strict_types=1);

namespace PHPolygon\System;

use PHPolygon\Animation\PoseLibrary;
use PHPolygon\Animation\PoseRig;
use PHPolygon\Component\PosePlayer;
use PHPolygon\Component\SkinnedMeshRenderer;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\AbstractSystem;
use PHPolygon\ECS\World;
use PHPolygon\Geometry\SkinnedMeshData;
use PHPolygon\Geometry\SkinnedMeshRegistry;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Command\DrawSkinnedMesh;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\Command\SetPlanarMirror;
use PHPolygon\Rendering\Frustum;
use PHPolygon\Rendering\MeshBounds;
use PHPolygon\Rendering\Reflection\MirrorPlane;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Runtime\PerfProfiler;
use PHPolygon\Visibility\VisibilityService;

/**
 * Emits {@see DrawSkinnedMesh} for every {@see SkinnedMeshRenderer} with a Transform3D.
 *
 * Register it AFTER Camera3DSystem and BEFORE Renderer3DSystem (which submits and clears
 * the command list), and PosePlayerSystem as its own documentation says. Without a
 * SkinnedMeshRenderer in the world it adds nothing and touches nothing. The renderer
 * draws the commands only with GPU skinning (VioRenderer3D::skinningAvailable()).
 *
 * Per frame and figure:
 * - culling as for a MeshRenderer: dormancy, camera frustum, fog far, screen-size drop
 *   (PHPOLYGON_LOD_NEAR / PHPOLYGON_LOD_RATIO), the sun's caster volume for a figure
 *   outside the view (shadow-only draw) and a planar mirror's frustum; PHPOLYGON_NO_CULL=1
 *   switches it off. The figure is one sphere around the registered spheres of its parts'
 *   base meshes, so register those with bounds that hold every pose.
 * - the LOD level of each part from the camera's distance to that sphere's centre
 *   ({@see SkinnedMeshRegistry::registerLods()}).
 * - the palette: the component's own, or built from the PosePlayer's current pose; figures
 *   in the same pose of the same rig and skeleton share one, and a figure whose pose did
 *   not change keeps it.
 * - figures that draw the same mesh with the same material and flags become ONE instanced
 *   command. The last frame's palettes go along when a pose changed, for motion vectors.
 */
class SkinnedMeshRendererSystem extends AbstractSystem
{
    private const DEFAULT_LOD_NEAR  = 45.0;
    private const DEFAULT_LOD_RATIO = 0.004;

    /** Multiplies the distance LOD steps are chosen by: above 1 coarser sooner (a quality setting). */
    public float $lodDistanceScale = 1.0;

    /** Share of a step's distance a figure has to come back inside it before the finer level returns (design value). */
    public float $lodHysteresis = 0.05;

    /**
     * Levels the shadow maps draw below the camera's level (0 = the same mesh). Above 0 a
     * part casts through a separate shadow-only command with the coarser mesh, which no
     * mirror draws.
     */
    public int $shadowLodOffset = 0;

    private readonly float $lodNearDistance;
    private readonly float $minScreenRatio;

    /** @var array<string, array{0: string, 1: PoseRig}> pose key => packed palette (the rig keeps its object id taken) */
    private array $poseCache = [];

    /** @var array<int, array<string, array{0: PosePlayer, 1: int, 2: PoseRig, 3: string}>> entity => skeleton => [player, revision, rig, pose key] */
    private array $entityPose = [];

    /** @var array<int, array<string, string>> entity => skeleton => palette drawn last frame */
    private array $lastPalette = [];

    /** @var array<int, array<string, int>> entity => base mesh => LOD level drawn last */
    private array $lodLevels = [];

    /** @var array<string, array{0: float, 1: float, 2: float, 3: float}|null> parts' mesh ids => figure sphere */
    private array $figureSpheres = [];

    /** @var array<string, string> skeleton => bind-pose palette */
    private array $bindPalettes = [];

    private int $registryGeneration = -1;

    /** @var array{figures: int, drawn: int, shadowOnly: int, culled: int, commands: int, instances: int, palettes: int, solved: int} */
    private array $stats = ['figures' => 0, 'drawn' => 0, 'shadowOnly' => 0, 'culled' => 0, 'commands' => 0, 'instances' => 0, 'palettes' => 0, 'solved' => 0];

    public function __construct(private readonly RenderCommandList $commandList)
    {
        $ratio = getenv('PHPOLYGON_LOD_RATIO');
        $this->minScreenRatio = ($ratio !== false && is_numeric($ratio)) ? (float) $ratio : self::DEFAULT_LOD_RATIO;
        $near = getenv('PHPOLYGON_LOD_NEAR');
        $this->lodNearDistance = ($near !== false && is_numeric($near)) ? (float) $near : self::DEFAULT_LOD_NEAR;
    }

    /**
     * What the last render() did: figures seen, drawn for the camera, emitted for shadows or
     * mirrors only, culled; commands and instances emitted; distinct palettes in use and
     * palettes built anew.
     *
     * @return array{figures: int, drawn: int, shadowOnly: int, culled: int, commands: int, instances: int, palettes: int, solved: int}
     */
    public function stats(): array
    {
        return $this->stats;
    }

    public function onWorldClear(World $world): void
    {
        $this->reset();
    }

    public function render(World $world): void
    {
        /** @var array<int, SkinnedMeshRenderer> $figures */
        $figures = $world->componentPool(SkinnedMeshRenderer::class);
        $this->stats = ['figures' => 0, 'drawn' => 0, 'shadowOnly' => 0, 'culled' => 0, 'commands' => 0, 'instances' => 0, 'palettes' => 0, 'solved' => 0];
        if ($figures === []) {
            $this->reset();
            return;
        }
        PerfProfiler::begin('render3d.skinned');
        try {
            $this->emit($world, $figures);
        } finally {
            PerfProfiler::end();
        }
    }

    private function reset(): void
    {
        $this->poseCache = [];
        $this->entityPose = [];
        $this->lastPalette = [];
        $this->lodLevels = [];
        $this->figureSpheres = [];
        $this->bindPalettes = [];
    }

    /** @param array<int, SkinnedMeshRenderer> $figures */
    private function emit(World $world, array $figures): void
    {
        if ($this->registryGeneration !== SkinnedMeshRegistry::generation()) {
            $this->registryGeneration = SkinnedMeshRegistry::generation();
            $this->figureSpheres = [];
        }
        $visibility = VisibilityService::forWorld($world);
        $visibility->beginFrameFrom($world, $this->commandList);
        $frame = $visibility->frame();
        $camera = $this->commandList->lastOfType(SetCamera::class);
        $eye = $frame !== null ? $frame->cameraPosition : $camera?->viewMatrix->inverse()->getTranslation();

        $mirror = $this->commandList->lastOfType(SetPlanarMirror::class);
        $mirrorPlanes = null;
        if ($frame !== null && $camera !== null && $mirror !== null) {
            $mirroredView = MirrorPlane::mirroredView($camera->viewMatrix, $mirror->center, $mirror->normal);
            $mirrorPlanes = Frustum::planes(MirrorPlane::obliqueProjection($camera->projectionMatrix, $mirroredView, $mirror->center, $mirror->normal, $mirror->clipBias), $mirroredView);
        }
        $nearSq = $this->lodNearDistance * $this->lodNearDistance;
        $ratioSq = $this->minScreenRatio * $this->minScreenRatio;

        /** @var array<string, array{mesh: string, material: string, casts: bool, shadowOnly: bool, layers: int, sphere: array{0: float, 1: float, 2: float, 3: float}, models: list<Mat4>, index: list<int>, slots: array<string, int>, palettes: list<string>, prev: list<string>, moved: bool}> $groups */
        $groups = [];
        $usedPoses = [];
        $entityPose = [];
        $lastPalette = [];
        $lodLevels = [];
        $strings = [];

        foreach ($figures as $id => $figure) {
            if (!$figure->visible || $figure->parts === [] || $world->isDormant($id)) {
                continue;
            }
            $transform = $world->tryGetComponent($id, Transform3D::class);
            if (!$transform instanceof Transform3D) {
                continue;
            }
            $local = $this->figureSphere($figure);
            if ($local === null) {
                continue;
            }
            $this->stats['figures']++;
            $sphereKey = pack('e4', ...$local);
            $model = $transform->worldMatrix;
            $centre = $model->transformPoint(new Vec3($local[0], $local[1], $local[2]));
            $radius = $local[3] * MeshBounds::maxAxisScale($model);
            $distanceSq = $eye === null ? 0.0 : $eye->distanceSquaredTo($centre);

            $shadowOnly = $figure->hiddenFromMainCamera;
            $casts = $figure->castShadows;
            if ($visibility->seesSphere($centre->x, $centre->y, $centre->z, $radius)) {
                if ($frame !== null && $distanceSq > $nearSq && $radius * $radius < $ratioSq * $distanceSq) {
                    $this->stats['culled']++;
                    continue;
                }
            } elseif ($casts && $visibility->castsShadowSphere($centre->x, $centre->y, $centre->z, $radius)) {
                $shadowOnly = true;
            } elseif ($mirrorPlanes !== null && $mirror !== null && ($figure->renderLayers & $mirror->layerMask) !== 0
                && !Frustum::sphereOutside($mirrorPlanes, $centre->x, $centre->y, $centre->z, $radius)) {
                $shadowOnly = true;
                $casts = false;
            } else {
                $this->stats['culled']++;
                continue;
            }
            $this->stats[$shadowOnly ? 'shadowOnly' : 'drawn']++;

            $distance = sqrt($distanceSq) * $this->lodDistanceScale;
            $given = $figure->palette();
            $player = null;
            $rig = null;
            if ($given === null) {
                $player = $world->tryGetComponent($figure->poseEntityId ?? $id, PosePlayer::class);
                if ($player instanceof PosePlayer) {
                    $rig = PoseLibrary::rig($player->rig);
                } else {
                    $player = null;
                }
            }
            /** @var array<string, array{0: string, 1: string, 2: string}> $palettes skeleton => [palette, last frame's, pair key] */
            $palettes = [];

            foreach ($figure->parts as $part) {
                $base = $part['mesh'];
                $meshId = $base;
                $level = 0;
                if (SkinnedMeshRegistry::hasLods($base)) {
                    $level = SkinnedMeshRegistry::lodLevel($base, $distance, $this->lodLevels[$id][$base] ?? 0, $this->lodHysteresis);
                    $lodLevels[$id][$base] = $level;
                    $meshId = SkinnedMeshRegistry::lodMesh($base, $level);
                }
                if ($meshId === null) {
                    continue;
                }
                $skeleton = SkinnedMeshRegistry::skeletonKey($meshId);
                if ($skeleton === null) {
                    continue;
                }
                if (!isset($palettes[$skeleton])) {
                    if ($given !== null) {
                        $current = $given;
                    } elseif ($player !== null && $rig !== null) {
                        $memo = $this->entityPose[$id][$skeleton] ?? null;
                        if ($memo !== null && $memo[0] === $player && $memo[1] === $player->poseRevision && $memo[2] === $rig && isset($this->poseCache[$memo[3]])) {
                            $key = $memo[3];
                        } else {
                            $pose = $player->rawPose ?? [[], null];
                            $key = $skeleton . spl_object_id($rig) . ':' . self::poseBytes($pose);
                            if (!isset($this->poseCache[$key])) {
                                $this->poseCache[$key] = [$this->solve($meshId, $rig, $pose), $rig];
                                $this->stats['solved']++;
                            }
                        }
                        $usedPoses[$key] = $this->poseCache[$key];
                        $entityPose[$id][$skeleton] = [$player, $player->poseRevision, $rig, $key];
                        $current = $this->poseCache[$key][0];
                    } else {
                        $current = $this->bindPalette($skeleton, $meshId);
                    }
                    // Meshes of one skeleton key have the same joints: checked once per figure and skeleton.
                    $joints = count(SkinnedMeshRegistry::jointNames($meshId) ?? []);
                    if (strlen($current) !== $joints * 64) {
                        throw new \InvalidArgumentException("SkinnedMeshRendererSystem: the palette of entity {$id} has " . (strlen($current) / 64) . " joints, mesh '{$meshId}' has {$joints}");
                    }
                    $previous = $this->lastPalette[$id][$skeleton] ?? $current;
                    if (strlen($previous) !== strlen($current)) {
                        $previous = $current;
                    }
                    $lastPalette[$id][$skeleton] = $current;
                    // Interned per frame: a short key for the pair instead of the palettes' bytes.
                    $pair = ($strings[$current] ??= count($strings)) . ':' . ($strings[$previous] ??= count($strings));
                    $palettes[$skeleton] = [$current, $previous, $pair];
                }
                [$current, $previous, $pair] = $palettes[$skeleton];

                $partCasts = $casts && ($part['castShadows'] ?? true);
                $proxy = null;
                if ($partCasts && $this->shadowLodOffset > 0 && SkinnedMeshRegistry::hasLods($base)) {
                    $shadowMesh = SkinnedMeshRegistry::lodMesh($base, $level + $this->shadowLodOffset);
                    if ($shadowMesh !== $meshId) {
                        $partCasts = false;
                        $proxy = $shadowMesh;
                    }
                }
                $this->add($groups, $meshId, $part['material'], $partCasts, $shadowOnly, $figure->renderLayers, $local, $sphereKey, $model, $pair, $current, $previous);
                if ($proxy !== null) {
                    // Layers 0: only the shadow maps draw it (the camera skips shadow-only, a mirror an empty mask).
                    $this->add($groups, $proxy, $part['material'], true, true, 0, $local, $sphereKey, $model, $pair, $current, $previous);
                }
            }
        }

        foreach ($groups as $g) {
            $this->commandList->add(new DrawSkinnedMesh(
                $g['mesh'],
                $g['material'],
                $g['models'],
                $g['palettes'],
                $g['index'],
                $g['casts'],
                $g['moved'] ? $g['prev'] : [],
                $g['shadowOnly'],
                $g['layers'],
                $g['sphere'],
            ));
            $this->stats['commands']++;
            $this->stats['instances'] += count($g['models']);
        }
        $this->stats['palettes'] = count($strings);

        // Only what this frame used survives: nothing grows with poses or entities that are gone.
        $this->poseCache = $usedPoses;
        $this->entityPose = $entityPose;
        $this->lastPalette = $lastPalette;
        $this->lodLevels = $lodLevels;
    }

    /**
     * @param array<string, array{mesh: string, material: string, casts: bool, shadowOnly: bool, layers: int, sphere: array{0: float, 1: float, 2: float, 3: float}, models: list<Mat4>, index: list<int>, slots: array<string, int>, palettes: list<string>, prev: list<string>, moved: bool}> $groups
     * @param array{0: float, 1: float, 2: float, 3: float} $sphere
     */
    private function add(array &$groups, string $mesh, string $material, bool $casts, bool $shadowOnly, int $layers, array $sphere, string $sphereKey, Mat4 $model, string $pair, string $current, string $previous): void
    {
        $key = $mesh . "\0" . $material . "\0" . ($casts ? 'c' : '-') . ($shadowOnly ? 's' : '-') . $layers . "\0" . $sphereKey;
        $groups[$key] ??= [
            'mesh' => $mesh, 'material' => $material, 'casts' => $casts, 'shadowOnly' => $shadowOnly, 'layers' => $layers,
            'sphere' => $sphere, 'models' => [], 'index' => [], 'slots' => [], 'palettes' => [], 'prev' => [], 'moved' => false,
        ];
        $group = &$groups[$key];
        $slot = $group['slots'][$pair] ?? null;
        if ($slot === null) {
            $slot = count($group['palettes']);
            $group['slots'][$pair] = $slot;
            $group['palettes'][] = $current;
            $group['prev'][] = $previous;
            if ($previous !== $current) {
                $group['moved'] = true;
            }
        }
        $group['models'][] = $model;
        $group['index'][] = $slot;
    }

    /**
     * A pose as bytes, the identity figures share palettes by (serialize() formats every
     * float as text, an order of magnitude slower).
     *
     * @param array{0: array<string, array{0: float, 1: float, 2: float, 3: float}>, 1: array{0: float, 1: float, 2: float}|null, 2?: array<string, array{0: float, 1: float, 2: float}>} $pose
     */
    private static function poseBytes(array $pose): string
    {
        $out = $pose[1] === null ? '' : pack('e3', ...$pose[1]);
        foreach ($pose[0] as $joint => $q) {
            $out .= "\0" . $joint . "\0" . pack('e4', $q[0], $q[1], $q[2], $q[3]);
        }
        // "\1" sets translations apart from rotations, which start with "\0".
        foreach ($pose[2] ?? [] as $joint => $t) {
            $out .= "\1" . $joint . "\0" . pack('e3', $t[0], $t[1], $t[2]);
        }

        return $out;
    }

    /** @param array{0: array<string, array{0: float, 1: float, 2: float, 3: float}>, 1: array{0: float, 1: float, 2: float}|null, 2?: array<string, array{0: float, 1: float, 2: float}>} $pose */
    private function solve(string $meshId, PoseRig $rig, array $pose): string
    {
        return SkinnedMeshData::packPalette(SkinnedMeshData::paletteFor(
            $rig,
            $pose,
            SkinnedMeshRegistry::jointNames($meshId) ?? [],
            SkinnedMeshRegistry::inverseBind($meshId) ?? [],
        ));
    }

    private function bindPalette(string $skeleton, string $meshId): string
    {
        return $this->bindPalettes[$skeleton] ??= str_repeat(
            SkinnedMeshData::packPalette([1.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 0.0, 1.0]),
            count(SkinnedMeshRegistry::jointNames($meshId) ?? []),
        );
    }

    /**
     * One local sphere around the registered spheres of the parts' base meshes.
     *
     * @return array{0: float, 1: float, 2: float, 3: float}|null null while none of them is registered
     */
    private function figureSphere(SkinnedMeshRenderer $figure): ?array
    {
        $ids = array_column($figure->parts, 'mesh');
        $key = implode("\0", $ids);
        if (array_key_exists($key, $this->figureSpheres)) {
            return $this->figureSpheres[$key];
        }
        $spheres = [];
        foreach ($ids as $id) {
            $s = SkinnedMeshRegistry::sphere($id);
            if ($s !== null) {
                $spheres[] = $s;
            }
        }
        if ($spheres === []) {
            return $this->figureSpheres[$key] = null;
        }
        $centre = [0.0, 0.0, 0.0];
        for ($a = 0; $a < 3; $a++) {
            $min = INF;
            $max = -INF;
            foreach ($spheres as $s) {
                $min = min($min, $s[$a] - $s[3]);
                $max = max($max, $s[$a] + $s[3]);
            }
            $centre[$a] = ($min + $max) / 2.0;
        }
        $radius = 0.0;
        foreach ($spheres as $s) {
            $radius = max($radius, sqrt(($s[0] - $centre[0]) ** 2 + ($s[1] - $centre[1]) ** 2 + ($s[2] - $centre[2]) ** 2) + $s[3]);
        }

        return $this->figureSpheres[$key] = [$centre[0], $centre[1], $centre[2], $radius];
    }
}
