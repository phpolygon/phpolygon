<?php

declare(strict_types=1);

/**
 * Per-entity CPU cost of a frame with many static mesh entities: visibility pass, command-list build
 * (Renderer3DSystem) and the renderer's submit, with the engine's own PerfProfiler sections, headless.
 *
 *   php benchmarks/entity-cost.php [mode] [entities] [chunks] [frames] [shadows|noshadows]
 *
 * mode: plain      one MeshRenderer per entity, not batchable (one DrawMesh each)
 *       batchable  MeshRenderer::$batchable (instanced per mesh+material after culling)
 *       chunked    batchable entities registered as StaticChunks (merged into the frame's batches)
 *       chunked-single  non-batchable entities registered as StaticChunks (cached DrawMesh objects)
 *       chunked-group   batchable, per-chunk instanced groups with bounds
 *
 * Env: BENCH_LOAD (a note printed with the result), PHPOLYGON_TEST_VIO_BACKEND (default d3d12),
 * BENCH_FAR (far plane, default 800), BENCH_MESHES (default 20), BENCH_MATERIALS (default 8).
 * The camera turns a little every frame (the view memo never hits, like in a moving game). WARP (the
 * default adapter) shows the PHP side and the C submit path, not GPU time: the numbers mean something
 * only relative to each other and with an otherwise idle machine.
 */

use PHPolygon\Component\DirectionalLight;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\Quality\AntiAliasing;
use PHPolygon\Rendering\Quality\ShadowQuality;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\VioRenderer3D;
use PHPolygon\Runtime\PerfProfiler;
use PHPolygon\System\Renderer3DSystem;
use PHPolygon\System\Transform3DSystem;

putenv('PHPOLYGON_PROFILE=1');
$root = getenv('BENCH_ROOT') ?: dirname(__DIR__);
require $root . '/vendor/autoload.php';

$mode = $argv[1] ?? 'plain';
$entities = (int) ($argv[2] ?? 6000);
$chunks = (int) ($argv[3] ?? 300);
$frames = (int) ($argv[4] ?? 40);
$shadows = ($argv[5] ?? 'shadows') === 'shadows';
$far = (float) (getenv('BENCH_FAR') ?: 800);
$meshCount = (int) (getenv('BENCH_MESHES') ?: 20);
$matCount = (int) (getenv('BENCH_MATERIALS') ?: 8);

$ctx = vio_create(getenv('PHPOLYGON_TEST_VIO_BACKEND') ?: 'd3d12', ['width' => 320, 'height' => 180, 'headless' => true, 'vsync' => false,
    'shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache']);
if ($ctx === false) {
    fwrite(STDERR, "no headless context\n");
    exit(1);
}

for ($i = 0; $i < $meshCount; $i++) {
    MeshRegistry::register("em{$i}", BoxMesh::generate(2.0 + $i * 0.3, 3.0 + ($i % 5), 2.0 + $i * 0.2));
}
for ($i = 0; $i < $matCount; $i++) {
    MaterialRegistry::register("emat{$i}", new Material(albedo: new Color(0.2 + $i * 0.1, 0.5, 0.3), useEnvironmentMap: false));
}

$renderer = new VioRenderer3D($ctx, 320, 180);
$renderer->applySettings(new GraphicsSettings(
    shadowQuality: $shadows ? ShadowQuality::Low : ShadowQuality::Off,
    bloom: false, hdr: false, antiAliasing: AntiAliasing::Off,
));

$list = new RenderCommandList();
$world = new World();
$transformSystem = new Transform3DSystem();
$world->addSystem($transformSystem);
$system = new Renderer3DSystem($renderer, $list);
$world->addSystem($system);

$sun = $world->createEntity();
$world->attachComponent($sun->id, new Transform3D(new Vec3(0.0, 10.0, 0.0), Quaternion::identity(), new Vec3(1.0, 1.0, 1.0)));
$world->attachComponent($sun->id, new DirectionalLight(new Vec3(-0.5, -1.0, -0.3), new Color(1.0, 1.0, 1.0), 1.0));

// Chunks on a grid, 40 m apart; entities fill the chunk's 32 m cell.
$perChunk = intdiv($entities, $chunks);
$cols = (int) ceil(sqrt($chunks * 1.4));
mt_srand(11);
$chunkApi = str_starts_with($mode, 'chunked');
$chunkIds = [];
$batchable = $mode !== 'plain' && $mode !== 'chunked-single';
for ($c = 0; $c < $chunks; $c++) {
    $ox = ($c % $cols) * 40.0 - $cols * 20.0;
    $oz = intdiv($c, $cols) * 40.0 - 200.0;
    $chunkEntities = [];
    for ($i = 0; $i < $perChunk; $i++) {
        $e = $world->createEntity();
        $world->attachComponent($e->id, new Transform3D(
            new Vec3($ox + mt_rand(0, 3000) / 100, mt_rand(0, 1500) / 100, $oz + mt_rand(0, 3000) / 100),
            Quaternion::identity(),
            new Vec3(1.0, 1.0, 1.0),
        ));
        $mesh = new MeshRenderer('em' . (($c * 7 + $i) % $meshCount), 'emat' . (($c + $i) % $matCount), true, true, false, $batchable);
        $world->attachComponent($e->id, $mesh);
        $chunkEntities[] = $e->id;
    }
    $chunkIds[$c] = $chunkEntities;
}
$world->update(0.016);
$transformSystem->update($world, 0.016);
if ($chunkApi) {
    $chunkRegistry = \PHPolygon\Rendering\StaticChunks::forWorld($world);
    foreach ($chunkIds as $c => $ids) {
        $chunkRegistry->define('chunk' . $c, $ids, groupInstancing: $mode === 'chunked-group');
    }
}

$reflect = new ReflectionMethod($system, 'renderCommands');

$frame = static function (int $f) use ($list, $reflect, $system, $world, $renderer, $far): void {
    $yaw = 0.3 + $f * 0.002;
    $eye = new Vec3(0.0, 30.0, -250.0);
    $view = Mat4::lookAt($eye, $eye->add(new Vec3(sin($yaw), -0.05, cos($yaw))), new Vec3(0.0, 1.0, 0.0));
    $list->add(new SetCamera($view, Mat4::perspective(deg2rad(60.0), 16 / 9, 0.1, $far)));
    PerfProfiler::begin('bench.build_commands');
    $reflect->invoke($system, $world);
    $list->runLateHooks($world);
    \PHPolygon\Rendering\TransparentDrawSorter::sortList($list);
    PerfProfiler::end();
    PerfProfiler::begin('bench.submit');
    $renderer->renderToImage($list, 320, 180, new Color(0.0, 0.0, 0.0));
    PerfProfiler::end();
    $list->clear();
};

for ($f = 0; $f < 5; $f++) {
    $frame($f);
}
$series = [];
$sections = ['bench.build_commands', 'render3d.visibility', 'bench.submit', 'render3d.submit.opaque', 'render3d.shadow.collect.sun', 'render3d.shadow.collect.local', 'render3d.shadow.collect.point', 'render3d.shadow.draw', 'visibility.begin_frame', 'render3d.shadow.collect.sun.classify', 'render3d.shadow.collect.sun.group', 'render3d.shadow.collect.sun.resolve'];
for ($f = 0; $f < $frames; $f++) {
    PerfProfiler::reset();
    $frame(5 + $f);
    $snap = PerfProfiler::snapshot();
    foreach ($sections as $s) {
        $series[$s][] = ($snap[$s]['totalNs'] ?? 0) / 1e6;
    }
}
$med = static function (array $v): float {
    sort($v);

    return $v[intdiv(count($v), 2)];
};
$vis = count(\PHPolygon\Visibility\VisibilityService::forWorld($world)->visibleEntities());
printf("visible=%d mode=%s entities=%d chunks=%d frames=%d shadows=%s load=%s\n", $vis, $mode, $entities, $chunks, $frames, $shadows ? 'on' : 'off', getenv('BENCH_LOAD') ?: '?');
foreach ($sections as $s) {
    printf("  %-26s median %7.2f ms  min %7.2f ms  (%.2f us/entity median)\n", $s, $med($series[$s]), min($series[$s]), $med($series[$s]) * 1000 / $entities);
}
