<?php

declare(strict_types=1);

namespace PHPolygon\Scene;

use PHPolygon\Geometry\MeshData;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Geometry\PackedMeshData;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;

/**
 * A part of a scene as one string, so it can be built in a worker thread and taken over by the thread that
 * owns the world: the declarations a build callback makes, plus the meshes and materials it registers on the way.
 *
 * ```php
 * // worker
 * return SceneFragment::capture(static fn (SceneBuilder $b) => Harbour::build($b));
 * // main thread
 * SceneFragment::apply($fragment, $builder);
 * ```
 *
 * The string form is deliberate. Objects handed back by `parallel` keep pointing into the worker's memory
 * (see {@see \PHPolygon\Thread\WorkerValue}), and a `WeakMap` among them takes the process down; a serialized
 * string is a real copy, and anything that cannot be copied this way (a closure, a `WeakMap`) is refused with an
 * exception, so the caller can build that part on its own thread instead.
 *
 * The callback must be a pure function of its inputs and of what the registries held before: state it leaves
 * in statics stays in the worker, and a lazy mesh it registers is refused. Registrations that are already there
 * and equal are left untouched by {@see apply()}.
 *
 * A fragment is only meant to be applied by the process that captured it: never feed it external data.
 */
final class SceneFragment
{
    private const string PACKED = 'p';

    private const string ARRAYS = 'a';

    private function __construct() {}

    /**
     * @param \Closure(SceneBuilder): mixed $build
     * @throws \RuntimeException when what was built cannot leave the thread
     */
    public static function capture(\Closure $build): string
    {
        $versions = [];
        foreach (MeshRegistry::ids() as $id) {
            $versions[$id] = MeshRegistry::version((string) $id);
        }
        $pending = array_flip(MeshRegistry::pendingIds());
        $removals = MeshRegistry::removalGeneration();
        $materialVersion = MaterialRegistry::version();

        $builder = new SceneBuilder();
        $build($builder);

        if (MeshRegistry::removalGeneration() !== $removals) {
            throw new \RuntimeException('SceneFragment: the build removed meshes, which cannot be handed over.');
        }
        $lazy = [];
        foreach (MeshRegistry::pendingIds() as $id) {
            if (!isset($pending[$id])) {
                $lazy[$id] = true;
            }
        }
        if ($lazy !== []) {
            throw new \RuntimeException('SceneFragment: lazy meshes cannot be handed over: ' . implode(', ', array_keys($lazy)));
        }

        $meshes = [];
        foreach (MeshRegistry::ids() as $id) {
            if (MeshRegistry::version((string) $id) !== ($versions[$id] ?? 0)) {
                $meshes[$id] = self::encodeMesh((string) $id);
            }
        }

        try {
            return serialize([$builder, $meshes, MaterialRegistry::changedSince($materialVersion)]);
        } catch (\Throwable $e) {
            throw new \RuntimeException('SceneFragment: ' . $e->getMessage(), 0, $e);
        }
    }

    /** Append the fragment's declarations to $into and register what it brought along. */
    public static function apply(string $fragment, SceneBuilder $into): void
    {
        /** @var array{0: SceneBuilder, 1: array<string, array<int, string|null>>, 2: array<string, Material>} $parts */
        $parts = unserialize($fragment);
        [$builder, $meshes, $materials] = $parts;

        foreach ($meshes as $id => $encoded) {
            self::registerMesh((string) $id, $encoded);
        }
        foreach ($materials as $id => $material) {
            if (MaterialRegistry::get((string) $id) != $material) {
                MaterialRegistry::register((string) $id, $material);
            }
        }
        $into->adopt($builder);
    }

    /** @return array<int, string|null> */
    private static function encodeMesh(string $id): array
    {
        $packed = MeshRegistry::packed($id);
        if ($packed !== null) {
            return [self::PACKED, $packed->pack(), MeshRegistry::gpuVertices($id)];
        }
        $mesh = MeshRegistry::get($id) ?? throw new \RuntimeException("SceneFragment: mesh '{$id}' is gone.");

        // Doubles, not the GPU's floats: every value arrives as built. A whole number a builder wrote as int
        // arrives as the float the MeshData contract declares.
        return [
            self::ARRAYS,
            pack('e*', ...$mesh->vertices),
            pack('e*', ...$mesh->normals),
            pack('e*', ...$mesh->uvs),
            pack('V*', ...$mesh->indices),
            $mesh->tangents === null ? null : pack('e*', ...$mesh->tangents),
        ];
    }

    /** @param array<int, string|null> $encoded */
    private static function registerMesh(string $id, array $encoded): void
    {
        $isPending = in_array($id, MeshRegistry::pendingIds(), true);
        if ($encoded[0] === self::PACKED) {
            $bytes = (string) $encoded[1];
            if (MeshRegistry::packed($id)?->pack() !== $bytes) {
                MeshRegistry::registerPacked($id, PackedMeshData::unpack($bytes), $encoded[2] ?? null);
            }

            return;
        }
        $mesh = new MeshData(
            vertices: self::floats((string) $encoded[1]),
            normals: self::floats((string) $encoded[2]),
            uvs: self::floats((string) $encoded[3]),
            indices: self::ints((string) $encoded[4]),
            tangents: ($encoded[5] ?? null) === null ? null : self::floats($encoded[5]),
        );
        if (!$isPending && MeshRegistry::has($id) && MeshRegistry::get($id) == $mesh) {
            return;
        }
        MeshRegistry::register($id, $mesh);
    }

    /** @return list<float> */
    private static function floats(string $bytes): array
    {
        /** @var array<int, float> $values */
        $values = $bytes === '' ? [] : (unpack('e*', $bytes) ?: []);

        return array_values($values);
    }

    /** @return list<int> */
    private static function ints(string $bytes): array
    {
        /** @var array<int, int> $values */
        $values = $bytes === '' ? [] : (unpack('V*', $bytes) ?: []);

        return array_values($values);
    }
}
