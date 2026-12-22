<?php

declare(strict_types=1);

namespace PHPolygon\Geometry;

/**
 * Skinned meshes by id, the counterpart of {@see MeshRegistry} for
 * {@see \PHPolygon\Rendering\Command\DrawSkinnedMesh}: the renderer uploads the vertex
 * data (positions, normals, UVs, joint indices and weights) once per version and
 * poses it on the GPU from a bone palette, so nothing is re-registered per frame.
 *
 * A mesh is registered as PHP arrays ({@see register()}) or as byte strings
 * ({@see registerPacked()}); a packed one only becomes arrays when {@see get()} asks
 * for them. {@see registerLods()} names coarser meshes for a mesh, which
 * {@see \PHPolygon\System\SkinnedMeshRendererSystem} selects by distance.
 */
final class SkinnedMeshRegistry
{
    /** @var array<string, SkinnedMeshData> */
    private static array $meshes = [];
    /** @var array<string, PackedSkinnedMeshData> */
    private static array $packed = [];
    /** @var array<string, string> interleaved vertex bytes handed in with registerPacked(), until uploaded */
    private static array $gpuVertices = [];
    /** @var array<string, int> */
    private static array $versions = [];

    /** @var array<string, array{0: float, 1: float, 2: float, 3: float}> culling spheres: centre xyz, radius */
    private static array $spheres = [];

    /** @var array<string, string> skeleton identity per mesh (joint names and inverse bind) */
    private static array $skeletons = [];

    /** @var array<string, list<array{0: float, 1: ?string}>> LOD steps per base mesh: distance, mesh id */
    private static array $lods = [];

    /** Bumped by every change of the registry, for caches built from several entries. */
    private static int $generation = 0;

    /**
     * @param ?array{min: array{0: float, 1: float, 2: float}, max: array{0: float, 1: float, 2: float}} $bounds
     *        Local-space box that holds every pose the mesh is drawn in, e.g. {@see SkinnedMeshData::boundsOver()}
     *        over the clips' palettes. Without it the renderer culls with the bind-pose box grown by 50 %
     *        around its centre (a guess: arms swung out of the bind pose may leave it).
     */
    public static function register(string $id, SkinnedMeshData $mesh, ?array $bounds = null): void
    {
        unset(self::$packed[$id], self::$gpuVertices[$id]);
        self::$meshes[$id] = $mesh;
        self::registered($id, $mesh->jointNames, $mesh->inverseBind, $bounds, static function () use ($mesh): array {
            $b = $mesh->mesh->bounds();

            return ['min' => [$b['min']->x, $b['min']->y, $b['min']->z], 'max' => [$b['max']->x, $b['max']->y, $b['max']->z]];
        });
    }

    /**
     * {@see register()} for a mesh held as byte strings: no PHP float arrays are built, neither
     * here nor by a renderer whose `vio_mesh` takes raw strings.
     *
     * @param ?array{min: array{0: float, 1: float, 2: float}, max: array{0: float, 1: float, 2: float}} $bounds as for register()
     * @param ?string $gpuVertices {@see PackedSkinnedMeshData::gpuVertexBytes()} when the caller (a worker)
     *        already built them; released after the first upload
     */
    public static function registerPacked(string $id, PackedSkinnedMeshData $mesh, ?array $bounds = null, ?string $gpuVertices = null): void
    {
        if ($gpuVertices !== null && strlen($gpuVertices) !== $mesh->vertexCount() * PackedSkinnedMeshData::GPU_STRIDE) {
            throw new \InvalidArgumentException("SkinnedMeshRegistry: GPU vertex bytes of '{$id}' do not match its vertex count");
        }
        unset(self::$meshes[$id], self::$gpuVertices[$id]);
        self::$packed[$id] = $mesh;
        if ($gpuVertices !== null) {
            self::$gpuVertices[$id] = $gpuVertices;
        }
        self::registered($id, $mesh->jointNames, $mesh->inverseBind, $bounds, static function () use ($mesh): array {
            $b = $mesh->mesh->bounds();

            return ['min' => [$b['min']->x, $b['min']->y, $b['min']->z], 'max' => [$b['max']->x, $b['max']->y, $b['max']->z]];
        });
    }

    /**
     * @param list<string> $jointNames
     * @param list<list<float>> $inverseBind
     * @param ?array{min: array{0: float, 1: float, 2: float}, max: array{0: float, 1: float, 2: float}} $bounds
     * @param \Closure(): array{min: array{0: float, 1: float, 2: float}, max: array{0: float, 1: float, 2: float}} $bindBounds
     */
    private static function registered(string $id, array $jointNames, array $inverseBind, ?array $bounds, \Closure $bindBounds): void
    {
        self::$versions[$id] = (self::$versions[$id] ?? 0) + 1;
        self::$generation++;
        self::$skeletons[$id] = md5(serialize([$jointNames, $inverseBind]));
        $grow = 1.0;
        if ($bounds === null) {
            $bounds = $bindBounds();
            $grow = 1.5;
        }
        $cx = ($bounds['min'][0] + $bounds['max'][0]) / 2.0;
        $cy = ($bounds['min'][1] + $bounds['max'][1]) / 2.0;
        $cz = ($bounds['min'][2] + $bounds['max'][2]) / 2.0;
        $r = 0.5 * sqrt(($bounds['max'][0] - $bounds['min'][0]) ** 2 + ($bounds['max'][1] - $bounds['min'][1]) ** 2 + ($bounds['max'][2] - $bounds['min'][2]) ** 2);
        self::$spheres[$id] = [$cx, $cy, $cz, $r * $grow];
    }

    /**
     * Coarser meshes of $id for greater distances: from each step's distance (metres from the
     * camera) on, its mesh is drawn instead; a null mesh draws nothing from there on (small
     * parts). $id itself is level 0 and has to be registered, like every step's mesh, with the
     * same joint names. An empty list removes the steps. Selected by
     * {@see \PHPolygon\System\SkinnedMeshRendererSystem}; a hand-built DrawSkinnedMesh names its
     * mesh itself.
     *
     * @param list<array{0: float|int, 1: ?string}> $steps distances strictly ascending, above 0
     */
    public static function registerLods(string $id, array $steps): void
    {
        if (!self::has($id)) {
            throw new \InvalidArgumentException("SkinnedMeshRegistry: LOD base '{$id}' is not registered");
        }
        $clean = [];
        $last = 0.0;
        foreach ($steps as [$distance, $meshId]) {
            if ($distance <= $last) {
                throw new \InvalidArgumentException("SkinnedMeshRegistry: LOD distances of '{$id}' must be above 0 and strictly ascending");
            }
            $last = (float) $distance;
            if ($meshId !== null) {
                if (!self::has($meshId)) {
                    throw new \InvalidArgumentException("SkinnedMeshRegistry: LOD mesh '{$meshId}' is not registered");
                }
                if (self::jointNames($meshId) !== self::jointNames($id)) {
                    throw new \InvalidArgumentException("SkinnedMeshRegistry: LOD mesh '{$meshId}' has other joints than '{$id}'");
                }
            }
            $clean[] = [(float) $distance, $meshId];
        }
        if ($clean === []) {
            unset(self::$lods[$id]);
        } else {
            self::$lods[$id] = $clean;
        }
        self::$generation++;
    }

    /**
     * The level of $id at $distance: 0 = $id itself, n = the n-th step. With $current (the
     * level drawn so far) a step back to a finer level needs the distance to fall below the
     * step by the share $hysteresis, so a figure at a border does not flip every frame.
     */
    public static function lodLevel(string $id, float $distance, int $current = 0, float $hysteresis = 0.0): int
    {
        $level = 0;
        foreach (self::$lods[$id] ?? [] as $i => [$from, $_]) {
            $border = $current > $i ? $from * (1.0 - $hysteresis) : $from;
            if ($distance < $border) {
                break;
            }
            $level = $i + 1;
        }

        return $level;
    }

    /** The mesh id drawn at $level of $id; null = nothing. Levels past the last step take the last. */
    public static function lodMesh(string $id, int $level): ?string
    {
        $steps = self::$lods[$id] ?? [];
        if ($level <= 0 || $steps === []) {
            return $id;
        }

        return $steps[min($level, count($steps)) - 1][1];
    }

    public static function hasLods(string $id): bool
    {
        return isset(self::$lods[$id]);
    }

    /** @return array{0: float, 1: float, 2: float, 3: float}|null centre xyz and radius, local space */
    public static function sphere(string $id): ?array
    {
        return self::$spheres[$id] ?? null;
    }

    /** The mesh as arrays; a packed registration builds them here, once (expensive for big meshes). */
    public static function get(string $id): ?SkinnedMeshData
    {
        if (!isset(self::$meshes[$id]) && isset(self::$packed[$id])) {
            self::$meshes[$id] = self::$packed[$id]->toSkinnedMeshData();
        }

        return self::$meshes[$id] ?? null;
    }

    /** The byte-string form of a mesh registered with {@see registerPacked()}, else null. */
    public static function packed(string $id): ?PackedSkinnedMeshData
    {
        return self::$packed[$id] ?? null;
    }

    /** Whether the arrays of a mesh are in memory (always for {@see register()}, after {@see get()} for a packed one). */
    public static function hasArrays(string $id): bool
    {
        return isset(self::$meshes[$id]);
    }

    /** Interleaved vertex bytes handed in with {@see registerPacked()} that no renderer has uploaded yet. */
    public static function gpuVertices(string $id): ?string
    {
        return self::$gpuVertices[$id] ?? null;
    }

    public static function releaseGpuVertices(string $id): void
    {
        unset(self::$gpuVertices[$id]);
    }

    /** @return list<string>|null the joint order of the mesh's palettes, without building arrays */
    public static function jointNames(string $id): ?array
    {
        return isset(self::$meshes[$id]) ? self::$meshes[$id]->jointNames : (isset(self::$packed[$id]) ? self::$packed[$id]->jointNames : null);
    }

    /** @return list<list<float>>|null */
    public static function inverseBind(string $id): ?array
    {
        return isset(self::$meshes[$id]) ? self::$meshes[$id]->inverseBind : (isset(self::$packed[$id]) ? self::$packed[$id]->inverseBind : null);
    }

    /** Equal for meshes that take the same palettes (same joint names and inverse bind matrices). */
    public static function skeletonKey(string $id): ?string
    {
        return self::$skeletons[$id] ?? null;
    }

    public static function has(string $id): bool
    {
        return isset(self::$meshes[$id]) || isset(self::$packed[$id]);
    }

    /** Whether any skinned mesh is registered (plain or packed). */
    public static function any(): bool
    {
        return self::$meshes !== [] || self::$packed !== [];
    }

    /** Bumped by every register(); the renderer re-uploads on a change. */
    public static function version(string $id): int
    {
        return self::$versions[$id] ?? 0;
    }

    /** Bumped by every register(), registerLods() and clear(). */
    public static function generation(): int
    {
        return self::$generation;
    }

    public static function clear(): void
    {
        self::$meshes = [];
        self::$packed = [];
        self::$gpuVertices = [];
        self::$versions = [];
        self::$spheres = [];
        self::$skeletons = [];
        self::$lods = [];
        self::$generation++;
    }
}
