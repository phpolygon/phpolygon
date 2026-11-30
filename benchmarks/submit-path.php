<?php

declare(strict_types=1);

/**
 * Main-pass submit cost of instanced batches: the engine's own PerfProfiler sections around the opaque and
 * shadow submit (`render3d.submit.opaque`, `render3d.shadow.draw`: PHP plus the vio call, no GPU wait) for N
 * resident instanced batches (cells of 40 batches, 20 meshes x 8 materials), headless, tiny target.
 *
 *   BENCH_ROOT=<engine checkout> php [-c php-with-new-vio.ini] benchmarks/submit-path.php [mode] [batches] [reps] [off|shadows]
 *
 * Env: BENCH_INSTANCES (instances per batch, default 4), BENCH_BATCH=1 (batched shadow submit), BENCH_LOAD (a
 * note printed with the result: write down what else the machine was doing).
 * mode: packed (packed strings, every draw copies its bytes) | sink (persistent php-vio buffers).
 * `sink` needs php-vio with vio_instance_buffer. The numbers are meaningful only relative to each
 * other and only when the machine is otherwise idle: alternate the modes across runs and write down the
 * load. WARP (the default adapter) shows the PHP side and the C submit path, not GPU time.
 */

use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Mat4;
use PHPolygon\Rendering\CellInstanceBuffers;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\SetAmbientLight;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\Command\SetDirectionalLight;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\Quality\AntiAliasing;
use PHPolygon\Rendering\Quality\ShadowQuality;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\VioRenderer3D;
use PHPolygon\Runtime\PerfProfiler;

putenv('PHPOLYGON_PROFILE=1');
$root = getenv('BENCH_ROOT') ?: dirname(__DIR__);
require $root . '/vendor/autoload.php';

$mode = $argv[1] ?? 'packed';
$batches = (int) ($argv[2] ?? 600);
$reps = (int) ($argv[3] ?? 15);
$shadows = ($argv[4] ?? 'off') === 'shadows';
$instances = (int) (getenv('BENCH_INSTANCES') ?: 4);

$ctx = vio_create(getenv('PHPOLYGON_TEST_VIO_BACKEND') ?: 'd3d12', ['width' => 64, 'height' => 48, 'headless' => true, 'vsync' => false,
    'shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache']);
if ($ctx === false) {
    fwrite(STDERR, "no headless context\n");
    exit(1);
}

$meshes = 20;
$materials = 8;
for ($i = 0; $i < $meshes; $i++) {
    MeshRegistry::register("bm{$i}", BoxMesh::generate(0.2 + $i * 0.01, 0.2, 0.2));
}
for ($i = 0; $i < $materials; $i++) {
    MaterialRegistry::register("bmat{$i}", new Material(albedo: new Color(0.2 + $i * 0.1, 0.5, 0.3), useEnvironmentMap: false));
}

$renderer = new VioRenderer3D($ctx, 64, 48);
$renderer->applySettings(new GraphicsSettings(
    shadowQuality: $shadows ? ShadowQuality::Low : ShadowQuality::Off,
    bloom: false, hdr: false, antiAliasing: AntiAliasing::Off,
));

if (getenv('BENCH_BATCH') === '1' && method_exists($renderer, 'setBatchedSubmit')) {
    $renderer->setBatchedSubmit(true);
}
$sink = $mode === 'sink' ? $renderer->createInstanceBufferSink() : null;
if ($mode === 'sink' && $sink === null) {
    fwrite(STDERR, "php-vio has no vio_instance_buffer\n");
    exit(2);
}
$cells = new CellInstanceBuffers(sink: $sink);
mt_srand(7);
for ($b = 0; $b < $batches; $b++) {
    $bytes = '';
    for ($i = 0; $i < $instances; $i++) {
        $bytes .= pack('g16', 1, 0, 0, 0, 0, 1, 0, 0, 0, 0, 1, 0, mt_rand(-300, 300) / 100, mt_rand(-200, 200) / 100, -6.0 - ($b % 7), 1.0);
    }
    $cells->set('cell' . intdiv($b, 40), 'bm' . ($b % $meshes), 'bmat' . ($b % $materials) . '', $bytes);
}

$list = new RenderCommandList();
$list->add(new SetCamera(Mat4::identity(), Mat4::perspective(deg2rad(60.0), 64 / 48, 0.1, 60.0)));
$list->add(new SetAmbientLight(new Color(1.0, 1.0, 1.0), 0.5));
if ($shadows) {
    $list->add(new SetDirectionalLight(new Vec3(-0.4, -1.0, -0.3), new Color(1.0, 1.0, 1.0), 1.0));
}
$commands = $cells->commands();
foreach ($commands as $c) {
    $list->add($c);
}
$draws = count($commands);

for ($i = 0; $i < 3; $i++) {
    $renderer->renderToImage($list, 64, 48, new Color(0.0, 0.0, 0.0));
}
// PHPOLYGON_PROFILE=1 (set by this script): the engine's own sections around the opaque and shadow submit
// are the PHP + C time of the per-draw loop, without GPU waits.
PerfProfiler::reset();
$opaque = [];
$shadow = [];
for ($i = 0; $i < $reps; $i++) {
    PerfProfiler::reset();
    $renderer->renderToImage($list, 64, 48, new Color(0.0, 0.0, 0.0));
    $snap = PerfProfiler::snapshot();
    $opaque[] = ($snap['render3d.submit.opaque']['totalNs'] ?? 0) / 1e6;
    $shadow[] = ($snap['render3d.shadow.draw']['totalNs'] ?? 0) / 1e6;
}
$med = static function (array $v): float {
    sort($v);

    return $v[intdiv(count($v), 2)];
};
printf("mode=%s%s draws=%d x %d inst: opaque submit min %.2f ms (%.2f us/draw) median %.2f ms (%.2f us/draw), shadow draw min %.2f ms median %.2f ms (%.2f us/draw), load=%s
",
    $mode, getenv('BENCH_BATCH') === '1' ? '+batch' : '', $draws, $instances, min($opaque), min($opaque) * 1000 / max(1, $draws), $med($opaque), $med($opaque) * 1000 / max(1, $draws), min($shadow), $med($shadow), min($shadow) * 1000 / max(1, $draws), getenv('BENCH_LOAD') ?: '?');
