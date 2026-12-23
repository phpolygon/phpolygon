<?php

declare(strict_types=1);

/**
 * Where the CPU time of VioRenderer3D::render() goes, per named section (frame timeline, self time, median of the
 * recorded frames), headless on a tiny target: a yard-like scene of single meshes and instanced batches, the camera
 * moving a little every frame (or standing still with `still`).
 *
 *   BENCH_ROOT=<engine checkout> php benchmarks/submit-sections.php [moving|still] [frames] [meshes] [batches]
 *
 * Env: BENCH_TAA=1 runs the temporal MRT scene path, BENCH_SHADOWS=0 turns the sun shadow off, BENCH_LOAD is a note
 * printed with the result. The numbers say where the PHP time sits on this synthetic scene; they are not the numbers
 * of a game on a real GPU (the adapter is printed). Run it alone on an idle machine, several times.
 */

use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\CellInstanceBuffers;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\SetAmbientLight;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\Command\AddPointLight;
use PHPolygon\Rendering\Command\SetDirectionalLight;
use PHPolygon\Rendering\Command\SetFog;
use PHPolygon\Rendering\Command\SetSky;
use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\Quality\AntiAliasing;
use PHPolygon\Rendering\Quality\ScreenSpaceAO;
use PHPolygon\Rendering\Quality\ShadowQuality;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\VioRenderer3D;
use PHPolygon\Runtime\PerfProfiler;
use PHPolygon\Runtime\PerfTimeline;

putenv('PHPOLYGON_PROFILE=1');
$root = getenv('BENCH_ROOT') ?: dirname(__DIR__);
require $root . '/vendor/autoload.php';

$moving = ($argv[1] ?? 'moving') !== 'still';
$frames = (int) ($argv[2] ?? 120);
$singles = (int) ($argv[3] ?? 180);
$batches = (int) ($argv[4] ?? 100);

$ctx = vio_create(getenv('PHPOLYGON_TEST_VIO_BACKEND') ?: 'd3d12', ['width' => 64, 'height' => 48, 'headless' => true, 'vsync' => false,
    'shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache']);
if ($ctx === false) {
    fwrite(STDERR, "no headless context\n");
    exit(1);
}
$info = vio_backend_info($ctx);

$meshCount = 60;
$materialCount = 12;
for ($i = 0; $i < $meshCount; $i++) {
    MeshRegistry::register("sm{$i}", BoxMesh::generate(0.4 + $i * 0.01, 0.5, 0.4));
}
for ($i = 0; $i < $materialCount; $i++) {
    MaterialRegistry::register("smat{$i}", new Material(albedo: new Color(0.2 + $i * 0.05, 0.5, 0.3), useEnvironmentMap: false));
}
// BENCH_STAGE4=1: a richer frame (sky, fog, point lights, medium AO and shadows, TAA) so the sections of those passes run.
$stage4 = getenv('BENCH_STAGE4') === '1';
$taa = $stage4 || getenv('BENCH_TAA') === '1';
$renderer = new VioRenderer3D($ctx, 64, 48);
$renderer->applySettings(new GraphicsSettings(
    shadowQuality: getenv('BENCH_SHADOWS') === '0' ? ShadowQuality::Off : ($stage4 ? ShadowQuality::Medium : ShadowQuality::Low),
    ambientOcclusion: $stage4 ? ScreenSpaceAO::Medium : ScreenSpaceAO::Off,
    antiAliasing: $taa ? AntiAliasing::Taa : AntiAliasing::Off,
    bloom: false, hdr: false,
));

mt_srand(11);
$cells = new CellInstanceBuffers();
for ($b = 0; $b < $batches; $b++) {
    $bytes = '';
    for ($i = 0; $i < 4; $i++) {
        $bytes .= pack('g16', 1, 0, 0, 0, 0, 1, 0, 0, 0, 0, 1, 0, mt_rand(-1500, 1500) / 100, 0.25, mt_rand(-1500, 1500) / 100, 1.0);
    }
    $cells->set('cell' . intdiv($b, 25), 'sm' . ($b % $meshCount), 'smat' . ($b % $materialCount), $bytes);
}
$placements = [];
for ($i = 0; $i < $singles; $i++) {
    $placements[] = [mt_rand(0, $meshCount - 1), mt_rand(0, $materialCount - 1), mt_rand(-1500, 1500) / 100, mt_rand(-1500, 1500) / 100];
}
// A static entity hands the renderer the same matrix object every frame, as the engine's Transform3D does.
$matrices = array_map(static fn (array $p): Mat4 => Mat4::translation($p[2], 0.25, $p[3]), $placements);
$instanced = $cells->commands();

$build = static function (int $frame) use ($moving, $placements, $matrices, $instanced, $stage4): RenderCommandList {
    $x = $moving ? sin($frame * 0.05) * 4.0 : 0.0;
    $list = new RenderCommandList();
    $list->add(new SetCamera(
        Mat4::lookAt(new Vec3($x, 6.0, 14.0), new Vec3($x, 0.0, 0.0), new Vec3(0.0, 1.0, 0.0)),
        Mat4::perspective(deg2rad(60.0), 64 / 48, 0.1, 80.0),
    ));
    $list->add(new SetAmbientLight(new Color(0.2, 0.2, 0.25), 0.3));
    $list->add(new SetDirectionalLight(new Vec3(-0.4, -1.0, -0.3), new Color(1.0, 0.95, 0.9), 2.0));
    if ($stage4) {
        $list->add(new SetSky(new Vec3(0.4, 0.8, 0.3), new Color(1.0, 0.95, 0.85), 3.0, new Color(0.2, 0.4, 0.8), new Color(0.7, 0.8, 0.9), new Color(0.3, 0.3, 0.3)));
        $list->add(new SetFog(new Color(0.7, 0.8, 0.9), 20.0, 70.0));
        for ($l = 0; $l < 4; $l++) {
            $list->add(new AddPointLight(new Vec3(-6.0 + $l * 4.0, 3.0, 2.0), Color::white(), 4.0, 8.0, false, 0));
        }
    }
    foreach ($placements as $i => $p) {
        $list->add(new DrawMesh('sm' . $p[0], 'smat' . $p[1], $matrices[$i]));
    }
    foreach ($instanced as $c) {
        $list->add($c);
    }

    return $list;
};

$render = static function (int $frame) use ($renderer, $build, $ctx): void {
    $list = $build($frame);
    PerfProfiler::frameMark();
    // The engine's own frame shape: the swapchain target, no readback, the renderer's render() between begin and end.
    vio_clear($ctx, 0.0, 0.0, 0.0, 1.0);
    $renderer->beginFrame();
    vio_begin($ctx);
    PerfProfiler::begin('render3d.vio_submit');
    $renderer->render($list);
    PerfProfiler::end();
    $renderer->endFrame();
    vio_end($ctx);
};

for ($i = 0; $i < 12; $i++) {
    $render($i);
}
PerfProfiler::reset();
PerfProfiler::startTimeline(frames: $frames, skip: 1);
for ($i = 0; $i < $frames + 2; $i++) {
    $render(12 + $i);
}
$timeline = PerfProfiler::stopTimeline();
$report = PerfTimeline::analyse($timeline);
arsort($report['selfMs']);
printf("%s%s draws=%d single + %d batches, %d frames, backend=%s adapter=%s, load=%s\n", $moving ? 'moving camera' : 'still camera', $stage4 ? ' (stage-4-like frame)' : '', $singles, $batches, $report['frames'],
    is_array($info) ? ($info['backend'] ?? '?') : '?', is_array($info) ? ($info['device'] ?? '?') : '?', getenv('BENCH_LOAD') ?: '?');
printf("frame median %.2f ms (render() between begin and end, plus whatever the frame mark covers: the present wait on a software adapter)\n", $report['frameMs']['median']);
foreach ($report['selfMs'] as $name => $ms) {
    if ($ms >= 0.02) {
        printf("  %-44s self %6.2f ms  total %6.2f ms\n", $name, $ms, $report['totalMs'][$name] ?? 0.0);
    }
}

// The opaque pass's own steps and counters (per frame; a count is stored as 1 ms per item).
$snap = PerfProfiler::snapshot();
$perFrame = max(1, $report['frames'] + 2);
foreach ($snap as $name => $stat) {
    if (str_starts_with($name, 'render3d.count.opaque.')) {
        printf("  %-44s %8.1f per frame\n", $name, $stat['totalNs'] / 1e6 / $perFrame);
    } elseif (str_starts_with($name, 'render3d.submit.opaque.step.') || str_starts_with($name, 'render3d.submit.opaque.native') || str_starts_with($name, 'render3d.submit.opaque.unacc') || str_starts_with($name, 'render3d.submit.opaque.part.')) {
        printf("  %-44s %8.3f ms per frame\n", $name, $stat['totalNs'] / 1e6 / $perFrame);
    }
}
