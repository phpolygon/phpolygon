<?php

declare(strict_types=1);

/**
 * Cost of getting a dense streamed mesh to the GPU: PHP memory held and time, MeshData arrays through
 * `MeshRegistry::register()` against `MeshRegistry::registerPacked()` with raw `vio_mesh` strings.
 *
 *   BENCH_ROOT=<engine checkout> php [-c php-with-new-vio.ini] -d memory_limit=2G benchmarks/mesh-register.php [gridN] [reps]
 *
 * gridN x gridN quads (2 * gridN^2 triangles). The renderer is the real VioRenderer3D (headless, WARP unless
 * PHPOLYGON_TEST_VIO_BACKEND / hardware says otherwise), so the number is the whole `uploadMesh()`.
 * Needs a php-vio with raw vio_mesh strings for the packed rows.
 */

use PHPolygon\Geometry\MeshData;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Geometry\PackedMeshData;
use PHPolygon\Math\Mat4;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\Quality\AntiAliasing;
use PHPolygon\Rendering\Quality\ShadowQuality;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\VioRenderer3D;

require (getenv('BENCH_ROOT') ?: dirname(__DIR__)) . '/vendor/autoload.php';

$n = (int) ($argv[1] ?? 224);
$reps = (int) ($argv[2] ?? 3);

$verts = [];
$normals = [];
$uvs = [];
$idx = [];
for ($z = 0; $z <= $n; $z++) {
    for ($x = 0; $x <= $n; $x++) {
        array_push($verts, $x * 0.1, sin($x * 0.3) * cos($z * 0.3), $z * 0.1);
        array_push($normals, 0.0, 1.0, 0.0);
        array_push($uvs, $x / $n, $z / $n);
    }
}
for ($z = 0; $z < $n; $z++) {
    for ($x = 0; $x < $n; $x++) {
        $a = $z * ($n + 1) + $x;
        array_push($idx, $a, $a + $n + 1, $a + 1, $a + 1, $a + $n + 1, $a + $n + 2);
    }
}
$mesh = new MeshData($verts, $normals, $uvs, $idx);
$tris = intdiv(count($idx), 3);
$packed = PackedMeshData::fromMeshData($mesh);
$gpu = $packed->gpuVertexBytes();
unset($verts, $normals, $uvs, $idx);
printf("mesh: %d triangles, packed %.2f MB\n", $tris, $packed->byteSize() / 1048576);

$ctx = vio_create(getenv('PHPOLYGON_TEST_VIO_BACKEND') ?: 'd3d12', ['width' => 32, 'height' => 32, 'headless' => true, 'vsync' => false,
    'shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache']);
if ($ctx === false) {
    fwrite(STDERR, "no headless context\n");
    exit(1);
}
MaterialRegistry::register('m', new Material(albedo: new Color(0.5, 0.5, 0.5), useEnvironmentMap: false));
$renderer = new VioRenderer3D($ctx, 32, 32);
$renderer->applySettings(new GraphicsSettings(shadowQuality: ShadowQuality::Off, bloom: false, hdr: false, antiAliasing: AntiAliasing::Off));
$list = new RenderCommandList();
$list->add(new SetCamera(Mat4::identity(), Mat4::perspective(1.0, 1.0, 0.1, 50.0)));
$list->add(new DrawMesh('cell', 'm', Mat4::translation(0.0, 0.0, -5.0)));
$black = new Color(0.0, 0.0, 0.0);
// Warm the pipelines with a tiny mesh so the first upload is not charged for shader compilation.
MeshRegistry::register('cell', new MeshData([0, 0, 0, 1, 0, 0, 0, 1, 0], [0, 0, 1, 0, 0, 1, 0, 0, 1], [0, 0, 1, 0, 0, 1], [0, 1, 2]));
$renderer->renderToImage($list, 32, 32, $black);

foreach (['arrays', 'packed', 'packed+gpu'] as $mode) {
    $mem = [];
    $ms = [];
    for ($r = 0; $r < $reps; $r++) {
        MeshRegistry::unregister('cell');
        $renderer->renderToImage(new RenderCommandList(), 32, 32, $black);
        gc_collect_cycles();
        $before = memory_get_usage();
        // A distinct array copy (a shared one would hold no memory of its own); built outside the timed part.
        $fresh = $mode === 'arrays' ? $packed->toMeshData() : null;
        $t = hrtime(true);
        match ($mode) {
            'arrays' => MeshRegistry::register('cell', $fresh ?? $mesh),
            'packed' => MeshRegistry::registerPacked('cell', $packed),
            default => MeshRegistry::registerPacked('cell', $packed, $gpu),
        };
        // uploadMesh() runs when the first frame draws the mesh; the frame itself is a few pixels.
        $renderer->renderToImage($list, 32, 32, $black);
        $ms[] = (hrtime(true) - $t) / 1e6;
        unset($fresh);
        $mem[] = memory_get_usage() - $before;
    }
    sort($ms);
    printf("%-11s register + first draw: median %7.1f ms   PHP memory retained afterwards %6.2f MB (%d B/triangle)\n",
        $mode, $ms[intdiv($reps, 2)], $mem[$reps - 1] / 1048576, intdiv($mem[$reps - 1], max(1, $tris)));
}
printf("backend=%s load=%s\n", getenv('PHPOLYGON_TEST_VIO_BACKEND') ?: 'd3d12', getenv('BENCH_LOAD') ?: '?');
