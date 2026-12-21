<?php

declare(strict_types=1);

namespace PHPolygon\Character;

use PHPolygon\Geometry\MeshData;
use PHPolygon\Geometry\PackedMeshData;
use PHPolygon\Geometry\SkinnedMeshData;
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
     * @param array{meshes: list<string>, placements: list<array{0: int, 1: int, 2: list<float>, 3?: array{0: float, 1: float}}>, groups: int, skin?: list<list<array{0: int, 1: float}>>} $payload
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

    /**
     * {@see merge()} with the skin of the payload (`skin`: per placement the `[joint index, weight]` pairs, see
     * {@see FigureSkin::influences()}): the same meshes, byte for byte, plus per group the joint bytes (4 per vertex)
     * and the float32 weights (4 per vertex) of {@see \PHPolygon\Geometry\PackedSkinnedMeshData}. Every vertex of a
     * placement carries that placement's weights (rigid parts); unused slots are joint 0 with weight 0.
     *
     * @param array{meshes: list<string>, placements: list<array{0: int, 1: int, 2: list<float>, 3?: array{0: float, 1: float}}>, groups: int, skin?: list<list<array{0: int, 1: float}>>} $payload
     * @return list<array{0: string, 1: string, 2: string}> per group: packed mesh, joint bytes, weight bytes
     */
    public static function mergeSkinned(array $payload): array
    {
        $influences = $payload['skin'] ?? throw new \InvalidArgumentException('FigureMerger::mergeSkinned: the payload has no skin.');
        $meshes = self::merge($payload);
        /** @var array<int, int> $vertexCounts */
        $vertexCounts = [];
        $joints = array_fill(0, $payload['groups'], '');
        $weights = array_fill(0, $payload['groups'], '');
        foreach ($payload['placements'] as $i => $placement) {
            [$group, $mesh] = $placement;
            $vertexCounts[$mesh] ??= PackedMeshData::unpack($payload['meshes'][$mesh])->vertexCount;
            $slots = $influences[$i];
            $j = '';
            $w = [];
            for ($k = 0; $k < SkinnedMeshData::INFLUENCES; $k++) {
                $j .= pack('C', $slots[$k][0] ?? 0);
                $w[] = $slots[$k][1] ?? 0.0;
            }
            $joints[$group] .= str_repeat($j, $vertexCounts[$mesh]);
            $weights[$group] .= str_repeat(pack('g4', ...$w), $vertexCounts[$mesh]);
        }

        $out = [];
        foreach ($meshes as $g => $packed) {
            $out[] = [$packed, $joints[$g], $weights[$g]];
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
     * @return list<string>|list<array{0: string, 1: string, 2: string}> packed meshes; a payload with a skin gives
     *         per group the mesh, the joint bytes and the weight bytes
     */
    public static function job(mixed $payload, WorkerCache $cache): array
    {
        /** @var array{meshes: list<string>, placements: list<array{0: int, 1: int, 2: list<float>, 3?: array{0: float, 1: float}}>, groups: int, skin?: list<list<array{0: int, 1: float}>>} $payload */
        return isset($payload['skin']) ? self::mergeSkinned($payload) : self::merge($payload);
    }
}
