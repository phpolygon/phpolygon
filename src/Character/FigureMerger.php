<?php

declare(strict_types=1);

namespace PHPolygon\Character;

use PHPolygon\Geometry\MeshData;
use PHPolygon\Geometry\PackedMeshData;
use PHPolygon\Math\Mat4;
use PHPolygon\Thread\WorkerCache;

/**
 * Fuses the placed parts of a figure into one mesh per group. A pure function of its payload (packed source meshes,
 * 16-float matrices, group numbers; see {@see FigureMergeRequest::payload()}): it reads no registry, no kit and no
 * clock, so a worker thread gives the same bytes as the calling thread, and the result is the same for any number of
 * workers. Vertex data is float32 (the packed form), parts keep their order within a group.
 */
final class FigureMerger
{
    private function __construct() {}

    /**
     * @param array{meshes: list<string>, placements: list<array{0: int, 1: int, 2: list<float>, 3?: array{0: float, 1: float}}>, groups: int} $payload
     * @return list<string> one {@see PackedMeshData::pack()} string per group
     */
    public static function merge(array $payload): array
    {
        /** @var array<int, MeshData> $sources */
        $sources = [];
        /** @var array<int, list<array{0: MeshData, 1: Mat4}>> $byGroup */
        $byGroup = array_fill(0, $payload['groups'], []);
        foreach ($payload['placements'] as $placement) {
            [$group, $mesh, $matrix] = $placement;
            $sources[$mesh] ??= PackedMeshData::unpack($payload['meshes'][$mesh])->toMeshData();
            // A palette part reads one cell of the palette texture: every vertex gets the cell centre as UV.
            $source = isset($placement[3]) ? self::withUniformUv($sources[$mesh], $placement[3][0], $placement[3][1]) : $sources[$mesh];
            $byGroup[$group][] = [$source, new Mat4($matrix)];
        }

        $out = [];
        foreach ($byGroup as $parts) {
            $out[] = PackedMeshData::fromMeshData(MeshData::mergeTransformed($parts, false))->pack();
        }

        return $out;
    }

    private static function withUniformUv(MeshData $mesh, float $u, float $v): MeshData
    {
        $uvs = [];
        for ($i = 0, $n = $mesh->vertexCount(); $i < $n; $i++) {
            $uvs[] = $u;
            $uvs[] = $v;
        }

        return new MeshData($mesh->vertices, $mesh->normals, $uvs, $mesh->indices, $mesh->tangents);
    }

    /**
     * The `AsyncJobPool` handler: register it as `'PHPolygon\Character\FigureMerger::job'`, submit
     * {@see FigureMergeRequest::payload()}, and give the result value to {@see FigureMergeRequest::finish()}.
     *
     * @return list<string>
     */
    public static function job(mixed $payload, WorkerCache $cache): array
    {
        /** @var array{meshes: list<string>, placements: list<array{0: int, 1: int, 2: list<float>, 3?: array{0: float, 1: float}}>, groups: int} $payload */
        return self::merge($payload);
    }
}
