<?php

declare(strict_types=1);

namespace PHPolygon\Rendering;

use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\DrawMeshInstanced;

/**
 * Runs of the sorted opaque list ({@see OpaqueDrawOrder}): consecutive draws of one material
 * and one mesh (and, for single meshes, one moved flag). Everything a draw takes from its
 * material, its mesh and the program is the same for the whole run, so the renderer decides
 * it once - at the run's first draw, through the full path - and the draws that follow do only
 * what differs between them. Pure PHP; the renderer adds the checks on its own sticky state.
 */
final class OpaqueRuns
{
    private function __construct() {}

    /**
     * Whether $cur continues the run of $prev: same kind, material and mesh, and for single
     * meshes the same moved flag (a moved draw uploads its previous matrix).
     *
     * @param array{0: string, 1: string, 2: DrawMesh|DrawMeshInstanced, 3: Material, 4: int} $prev
     * @param array{0: string, 1: string, 2: DrawMesh|DrawMeshInstanced, 3: Material, 4: int} $cur
     */
    public static function continues(array $prev, array $cur): bool
    {
        return $prev[0] === $cur[0]
            && $prev[1] === $cur[1]
            && $prev[4] === $cur[4]
            && ($prev[2] instanceof DrawMesh) === ($cur[2] instanceof DrawMesh);
    }

    /**
     * The runs of a sorted list as [first index, length] pairs, in order.
     *
     * @param list<array{0: string, 1: string, 2: DrawMesh|DrawMeshInstanced, 3: Material, 4: int}> $opaque
     * @return list<array{0: int, 1: int}>
     */
    public static function group(array $opaque): array
    {
        $runs = [];
        $start = 0;
        $n = count($opaque);
        for ($i = 1; $i <= $n; $i++) {
            if ($i === $n || !self::continues($opaque[$i - 1], $opaque[$i])) {
                $runs[] = [$start, $i - $start];
                $start = $i;
            }
        }

        return $runs;
    }

    /**
     * Whether the draws after a run's first may take the short body of a single mesh: the
     * material has no per-draw work of its own (fur shells, tessellation, a shading rate of
     * its own), the textures of a run are kept (PHPOLYGON_PERF_TEXTURE_SKIP) and no per-draw
     * parameters ride along.
     */
    public static function singleMaySkip(Material $material, bool $textureSkip, bool $instanceParams): bool
    {
        return $textureSkip
            && !$instanceParams
            && $material->furLength <= 0.0
            && !($material->tessellation > 0.0)
            && $material->shadingRate === null;
    }

    /**
     * The same for an instanced draw: also nothing per-instance (textures are checked on the command).
     */
    public static function instancedMaySkip(Material $material): bool
    {
        return $material->furLength <= 0.0
            && !($material->tessellation > 0.0)
            && $material->shadingRate === null;
    }
}
