<?php

declare(strict_types=1);

/**
 * Static meshes registered as arrays or packed, then uploaded: what the PHP heap holds and what the
 * first upload costs, with and without a vio_mesh that takes raw strings (php-vio >= 2.48).
 *
 *   php benchmarks/packed-upload.php <arrays|packed|packed-interleaved> [meshes] [segments]
 *       packed-interleaved hands PackedMeshData::gpuVertexBytes() in at registration (what a worker does)
 *
 * Env: PHPOLYGON_TEST_VIO_BACKEND (default d3d12), BENCH_ADAPTER (part of an adapter's name).
 */

use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Geometry\PackedMeshData;
use PHPolygon\Geometry\SphereMesh;
use PHPolygon\Rendering\VioRenderer3D;

require dirname(__DIR__) . '/vendor/autoload.php';
ini_set('memory_limit', '-1');

$form = $argv[1] ?? 'packed';
$count = (int) ($argv[2] ?? 100);
$segments = (int) ($argv[3] ?? 100);

$adapter = getenv('BENCH_ADAPTER');
$ctx = vio_create(getenv('PHPOLYGON_TEST_VIO_BACKEND') ?: 'd3d12', ['width' => 64, 'height' => 64, 'headless' => true, 'headless_hardware' => true, 'vsync' => false]
    + (is_string($adapter) && $adapter !== '' ? ['adapter' => $adapter] : []));
if ($ctx === false) {
    fwrite(STDERR, "no headless context\n");
    exit(1);
}
$renderer = new VioRenderer3D($ctx, 64, 64);
$upload = \Closure::bind(function (string $id): bool {
    return $this->uploadMesh($id) !== null;
}, $renderer, VioRenderer3D::class);
$raw = \Closure::bind(function (): bool {
    return $this->rawMeshesSupported();
}, $renderer, VioRenderer3D::class)();

// Classes and generator code loaded before the baseline.
PackedMeshData::fromMeshData(SphereMesh::generate(1.0, 4, 4))->gpuVertexBytes();
gc_collect_cycles();
memory_reset_peak_usage();
$before = memory_get_usage();
$vertices = $triangles = 0;
for ($i = 0; $i < $count; $i++) {
    $mesh = SphereMesh::generate(1.0 + $i * 0.001, $segments, $segments);
    $vertices += $mesh->vertexCount();
    $triangles += $mesh->triangleCount();
    if ($form === 'arrays') {
        MeshRegistry::register("m{$i}", $mesh);
    } else {
        $packed = PackedMeshData::fromMeshData($mesh);
        MeshRegistry::registerPacked("m{$i}", $packed, $form === 'packed-interleaved' ? $packed->gpuVertexBytes() : null);
        unset($packed);
    }
    unset($mesh);
}
gc_collect_cycles();
$held = memory_get_usage() - $before;

memory_reset_peak_usage();
$beforeUpload = memory_get_usage();
$start = hrtime(true);
for ($i = 0; $i < $count; $i++) {
    if (!$upload("m{$i}")) {
        fwrite(STDERR, "upload failed\n");
        exit(1);
    }
}
$ms = (hrtime(true) - $start) / 1e6;
$peak = memory_get_peak_usage() - $beforeUpload;
gc_collect_cycles();
$after = memory_get_usage() - $before;

printf(
    "vio %s raw=%s %-18s %s | %d meshes, %d vertices, %d triangles | heap held: registered %.1f MB, after upload %.1f MB | upload %.0f ms, peak +%.1f MB | materialised %d, packed %d\n",
    phpversion('vio'),
    $raw ? 'yes' : 'no',
    $form,
    vio_backend_name($ctx),
    $count,
    $vertices,
    $triangles,
    $held / 1048576,
    $after / 1048576,
    $ms,
    $peak / 1048576,
    MeshRegistry::materialisedCount(),
    MeshRegistry::packedCount(),
);
