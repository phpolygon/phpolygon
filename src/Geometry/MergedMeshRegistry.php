<?php

declare(strict_types=1);

namespace PHPolygon\Geometry;

use InvalidArgumentException;
use LogicException;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;

/**
 * Many placed parts that stand still, merged into one world-space mesh under a
 * fixed id - one draw instead of one per part, for sets that change now and then
 * (a build site, a stock yard, the windows of a house). Calling
 * {@see register()} every frame is cheap while nothing changed: the mesh is only
 * rebuilt, and the renderer only uploads it again (new {@see MeshRegistry}
 * version), when the parts, their matrices, their source meshes or the bounds
 * differ. Re-using the id keeps a long session from piling up meshes.
 *
 * Pass a fixed bounds box that holds every content the id will ever have:
 * {@see \PHPolygon\Rendering\MeshBounds} keeps the first sphere it measured per
 * id, see {@see MeshData::withBoundsPoints()}. Entities drawing the mesh use the
 * identity transform. For simplified distance proxies see
 * {@see \PHPolygon\Rendering\Hlod\HlodBuilder}.
 */
final class MergedMeshRegistry
{
    /**
     * What each id was built from. The mesh objects are compared by identity.
     *
     * @var array<string, array{key: string, sources: list<MeshData>, mesh: MeshData}>
     */
    private static array $built = [];

    private function __construct() {}

    /**
     * Merge the parts and register the result as $meshId, if it differs from what
     * is registered there.
     *
     * Of each source mesh only the vertices up to the last used one are taken, so
     * bounds points of a part do not widen anything.
     *
     * @param list<array{0: string, 1: Mat4}> $parts mesh id and model matrix
     * @param ?Vec3 $boundsMin lower corner of the fixed bounds box (world space); both corners or none
     * @param ?Vec3 $boundsMax upper corner
     * @return bool whether the mesh was (re)registered
     * @throws LogicException when a part names a mesh that is not registered
     */
    public static function register(string $meshId, array $parts, ?Vec3 $boundsMin = null, ?Vec3 $boundsMax = null): bool
    {
        if (($boundsMin === null) !== ($boundsMax === null)) {
            throw new InvalidArgumentException('MergedMeshRegistry: give both corners of the bounds box or neither.');
        }
        $sources = [];
        $key = $boundsMin === null || $boundsMax === null
            ? ''
            : pack('e*', $boundsMin->x, $boundsMin->y, $boundsMin->z, $boundsMax->x, $boundsMax->y, $boundsMax->z);
        foreach ($parts as [$partId, $model]) {
            $sources[] = MeshRegistry::get($partId)
                ?? throw new LogicException("MergedMeshRegistry: mesh '{$partId}' is not registered.");
            $key .= strlen($partId) . ':' . $partId . pack('e*', ...$model->toArray());
        }
        $key = hash('xxh128', $key);

        $before = self::$built[$meshId] ?? null;
        if ($before !== null && $before['key'] === $key && $before['sources'] === $sources
            && MeshRegistry::has($meshId) && MeshRegistry::get($meshId) === $before['mesh']) {
            return false;
        }

        $placed = [];
        foreach ($parts as $i => [, $model]) {
            $placed[] = $sources[$i]->withoutUnusedTail()->transformed($model);
        }
        $mesh = MeshData::merge(...$placed);
        if ($boundsMin !== null && $boundsMax !== null) {
            $mesh = $mesh->withBoundsPoints($boundsMin, $boundsMax);
        }
        MeshRegistry::register($meshId, $mesh);
        self::$built[$meshId] = ['key' => $key, 'sources' => $sources, 'mesh' => $mesh];

        return true;
    }
}
