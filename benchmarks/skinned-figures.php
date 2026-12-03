<?php

declare(strict_types=1);

/**
 * Dense skinned figures: a synthetic figure of 100 parts on 33 joints (about 1.5 million
 * triangles at full density) with two LOD levels.
 *
 *   php benchmarks/skinned-figures.php memory <arrays|packed>
 *       heap held after registering the figure (all levels), the peak while doing so and
 *       the time of the first upload of every mesh
 *   php benchmarks/skinned-figures.php frame <hand|full|lod|lod-shadow> <distinct|shared> [figures] [frames]
 *       hand        DrawSkinnedMesh built here, one instanced command per part, full density
 *       full        SkinnedMeshRendererSystem, no LOD steps
 *       lod         SkinnedMeshRendererSystem with LOD steps at 8 m and 18 m
 *       lod-shadow  as lod, shadows one level coarser (shadowLodOffset 1)
 *       distinct    every figure in its own pose, shared: all in the same one
 *
 * Frame times are whole renderToImage() calls (1280x720, readback included, three shadow
 * cascades); the GPU frame time comes from the backend's timestamps (PHPOLYGON_PROFILE=1 is set).
 * Env: PHPOLYGON_TEST_VIO_BACKEND (default d3d12), BENCH_ADAPTER (part of an adapter's name). Use a
 * hardware adapter and an otherwise idle machine.
 */

use PHPolygon\Animation\Pose;
use PHPolygon\Animation\PoseClip;
use PHPolygon\Animation\PoseLibrary;
use PHPolygon\Animation\PoseRig;
use PHPolygon\Component\DirectionalLight;
use PHPolygon\Component\PosePlayer;
use PHPolygon\Component\SkinnedMeshRenderer;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MeshData;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Geometry\PackedMeshData;
use PHPolygon\Geometry\PackedSkinnedMeshData;
use PHPolygon\Geometry\SkinnedMeshData;
use PHPolygon\Geometry\SkinnedMeshRegistry;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\DrawSkinnedMesh;
use PHPolygon\Rendering\Command\SetAmbientLight;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\Command\SetDirectionalLight;
use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\Quality\ShadowQuality;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\VioRenderer3D;
use PHPolygon\System\PosePlayerSystem;
use PHPolygon\System\SkinnedMeshRendererSystem;
use PHPolygon\System\Transform3DSystem;

putenv('PHPOLYGON_PROFILE=1');
require dirname(__DIR__) . '/vendor/autoload.php';
ini_set('memory_limit', '-1');

const PARTS = 100;
const JOINTS = 33;
// segments around x along, per level: 15000, 2400 and 384 triangles per part.
const LEVELS = [[100, 75], [40, 30], [16, 12]];

function figureRig(): PoseRig
{
    $rig = (new PoseRig())->joint('j0', null, new Vec3(0.0, 0.9, 0.0));
    for ($j = 1; $j < JOINTS; $j++) {
        $rig->joint("j{$j}", 'j' . intdiv($j - 1, 2), new Vec3(($j % 2 === 0 ? 0.09 : -0.09), $j < 15 ? 0.12 : -0.1, 0.0));
    }

    return $rig;
}

/** @return array{0: list<float>, 1: list<list<float>>} bind-pose joint positions as flat list, inverse bind matrices */
function bind(PoseRig $rig): array
{
    $positions = [];
    $inverse = [];
    foreach ($rig->solveRaw([[], null]) as $j) {
        array_push($positions, $j[0], $j[1], $j[2]);
        $inverse[] = [1.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0, -$j[0], -$j[1], -$j[2], 1.0];
    }

    return [$positions, $inverse];
}

/**
 * One part: a short tube round its joint, blended to the parent joint at one end.
 *
 * @param list<float> $at joint positions
 * @return array{0: list<float>, 1: list<float>, 2: list<float>, 3: list<int>, 4: list<int>, 5: list<float>}
 */
function part(int $index, int $around, int $along, array $at): array
{
    $joint = $index % JOINTS;
    $parent = $joint === 0 ? 0 : intdiv($joint - 1, 2);
    $radius = 0.03 + 0.004 * intdiv($index, JOINTS);
    $pos = $nor = $uv = $idx = $joints = $weights = [];
    for ($v = 0; $v <= $along; $v++) {
        $t = $v / $along;
        for ($u = 0; $u <= $around; $u++) {
            $a = $u / $around * 2.0 * M_PI;
            $x = cos($a);
            $z = sin($a);
            array_push($pos, $at[$joint * 3] + $x * $radius, $at[$joint * 3 + 1] + ($t - 0.5) * 0.14, $at[$joint * 3 + 2] + $z * $radius);
            array_push($nor, $x, 0.0, $z);
            array_push($uv, $u / $around, $t);
            array_push($joints, $joint, $parent, 0, 0);
            $w = 0.5 + 0.5 * $t;
            array_push($weights, $w, 1.0 - $w, 0.0, 0.0);
        }
    }
    $row = $around + 1;
    for ($v = 0; $v < $along; $v++) {
        for ($u = 0; $u < $around; $u++) {
            $i = $v * $row + $u;
            array_push($idx, $i, $i + $row, $i + 1, $i + 1, $i + $row, $i + $row + 1);
        }
    }

    return [$pos, $nor, $uv, $idx, $joints, $weights];
}

/** @return array{0: int, 1: list<int>} triangles registered in total and per level */
function registerFigure(string $form, int $levels): array
{
    $rig = figureRig();
    [$at, $inverse] = bind($rig);
    $names = $rig->jointNames();
    $bounds = ['min' => [-0.9, -0.2, -0.9], 'max' => [0.9, 2.2, 0.9]];
    $total = 0;
    $perLevel = [];
    for ($level = 0; $level < $levels; $level++) {
        [$around, $along] = LEVELS[$level];
        $perLevel[$level] = 0;
        for ($i = 0; $i < PARTS; $i++) {
            [$pos, $nor, $uv, $idx, $joints, $weights] = part($i, $around, $along, $at);
            $id = $level === 0 ? "p{$i}" : "p{$i}_l{$level}";
            $perLevel[$level] += intdiv(count($idx), 3);
            if ($form === 'packed') {
                SkinnedMeshRegistry::registerPacked($id, new PackedSkinnedMeshData(
                    PackedMeshData::fromArrays($pos, $nor, $uv, $idx),
                    pack('C*', ...$joints),
                    pack('g*', ...$weights),
                    $names,
                    $inverse,
                ), $bounds);
            } else {
                SkinnedMeshRegistry::register($id, new SkinnedMeshData(new MeshData($pos, $nor, $uv, $idx), $joints, $weights, $names, $inverse), $bounds);
            }
            unset($pos, $nor, $uv, $idx, $joints, $weights);
        }
        $total += $perLevel[$level];
    }

    return [$total, $perLevel];
}

function context(): VioContext
{
    $adapter = getenv('BENCH_ADAPTER');
    $ctx = vio_create(getenv('PHPOLYGON_TEST_VIO_BACKEND') ?: 'd3d12', ['width' => 1280, 'height' => 720, 'headless' => true, 'headless_hardware' => true, 'vsync' => false,
        'shader_model' => 6, 'shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache']
        + (is_string($adapter) && $adapter !== '' ? ['adapter' => $adapter] : []));
    if ($ctx === false) {
        fwrite(STDERR, "no headless context\n");
        exit(1);
    }

    return $ctx;
}

function adapterName(VioContext $ctx): string
{
    $info = function_exists('vio_backend_info') ? vio_backend_info($ctx) : [];

    return vio_backend_name($ctx) . ' / ' . ($info['adapter'] ?? $info['device'] ?? '?');
}

function median(array $values): float
{
    sort($values);

    return $values[intdiv(count($values), 2)];
}

$task = $argv[1] ?? 'frame';

if ($task === 'memory') {
    $form = $argv[2] ?? 'arrays';
    $ctx = context();
    $renderer = new VioRenderer3D($ctx, 1280, 720);
    gc_collect_cycles();
    memory_reset_peak_usage();
    $before = memory_get_usage();
    $start = hrtime(true);
    [$total, $perLevel] = registerFigure($form, 3);
    $registerMs = (hrtime(true) - $start) / 1e6;
    gc_collect_cycles();
    $held = memory_get_usage() - $before;
    $peak = memory_get_peak_usage() - $before;
    memory_reset_peak_usage();
    $before = memory_get_usage();
    $upload = \Closure::bind(function (string $id): bool {
        return $this->uploadSkinMesh($id) !== null;
    }, $renderer, VioRenderer3D::class);
    $start = hrtime(true);
    foreach ([0, 1, 2] as $level) {
        for ($i = 0; $i < PARTS; $i++) {
            if (!$upload($level === 0 ? "p{$i}" : "p{$i}_l{$level}")) {
                fwrite(STDERR, "upload failed\n");
                exit(1);
            }
        }
    }
    $raw = \Closure::bind(function (): bool {
        return $this->rawMeshesSupported();
    }, $renderer, VioRenderer3D::class)();
    printf(
        "%s: vio %s raw=%s %s | %d triangles (levels %s) | held %.1f MB, peak while registering %.1f MB, register %.0f ms (generation included) | first upload %.0f ms, upload peak +%.1f MB, held after upload %+.1f MB\n",
        $form,
        phpversion('vio'),
        $raw ? 'yes' : 'no',
        adapterName($ctx),
        $total,
        implode('/', $perLevel),
        $held / 1048576,
        $peak / 1048576,
        $registerMs,
        (hrtime(true) - $start) / 1e6,
        (memory_get_peak_usage() - $before) / 1048576,
        (memory_get_usage() - $before) / 1048576,
    );
    exit(0);
}

$mode = $argv[2] ?? 'lod';
$shared = ($argv[3] ?? 'distinct') === 'shared';
$count = (int) ($argv[4] ?? 16);
$frames = (int) ($argv[5] ?? 30);

$ctx = context();
[, $perLevel] = registerFigure('packed', str_starts_with($mode, 'lod') ? 3 : 1);
if (str_starts_with($mode, 'lod')) {
    for ($i = 0; $i < PARTS; $i++) {
        SkinnedMeshRegistry::registerLods("p{$i}", [[8.0, "p{$i}_l1"], [18.0, "p{$i}_l2"]]);
    }
}
for ($m = 0; $m < 6; $m++) {
    MaterialRegistry::register("sm{$m}", new Material(albedo: new Color(0.3 + 0.1 * $m, 0.5, 0.4), roughness: 0.8));
}
MaterialRegistry::register('floor', new Material(albedo: new Color(0.6, 0.6, 0.6), roughness: 0.9));
MeshRegistry::register('floor', BoxMesh::generate(60.0, 0.1, 80.0));

$rig = figureRig();
PoseLibrary::registerRig('dense', $rig);
PoseLibrary::registerClip('move', PoseClip::procedural(2.0, true, static function (float $t): Pose {
    $angles = [];
    for ($j = 1; $j < JOINTS; $j++) {
        $angles["j{$j}"] = [8.0 * sin($t * M_PI + $j), 0.0, 6.0 * cos($t * M_PI + $j * 0.7)];
    }

    return Pose::degrees($angles);
}));

$world = new World();
$list = new RenderCommandList();
$world->addSystem(new PosePlayerSystem());
$world->addSystem(new Transform3DSystem());
$system = new SkinnedMeshRendererSystem($list);
$system->shadowLodOffset = $mode === 'lod-shadow' ? 1 : 0;
$world->addSystem($system);
$sunDir = new Vec3(0.35, -1.0, -0.25);
$world->createEntity()->attach(new DirectionalLight(direction: $sunDir, color: new Color(1.0, 1.0, 1.0), intensity: 2.0));

// Rows of four from 4 m to about 30 m in front of the camera.
$places = [];
for ($f = 0; $f < $count; $f++) {
    $places[] = new Vec3((($f % 4) - 1.5) * 1.6, 0.0, -4.0 - intdiv($f, 4) * 8.0 - ($f % 4) * 0.4);
}
foreach ($places as $f => $p) {
    $e = $world->createEntity();
    $e->attach(new Transform3D(position: $p));
    $figure = new SkinnedMeshRenderer();
    for ($i = 0; $i < PARTS; $i++) {
        $figure->addPart("p{$i}", 'sm' . ($i % 6));
    }
    $e->attach($figure);
    $player = new PosePlayer('dense', [], 'move');
    $player->time = $shared ? 0.0 : $f * 0.113;
    $e->attach($player);
}

$renderer = new VioRenderer3D($ctx, 1280, 720);
$renderer->applySettings(new GraphicsSettings(shadowQuality: ShadowQuality::Medium));
$view = Mat4::lookAt(new Vec3(0.0, 2.2, 1.0), new Vec3(0.0, 0.8, -12.0), new Vec3(0.0, 1.0, 0.0));
$projection = Mat4::perspective(deg2rad(60.0), 16.0 / 9.0, 0.1, 200.0);

$frameMs = [];
$buildMs = [];
$gpuMs = [];
$inverse = bind($rig)[1];
$names = $rig->jointNames();
for ($f = 0; $f < $frames + 8; $f++) {
    $world->update(1.0 / 60.0);
    $list->clear();
    $list->add(new SetCamera($view, $projection));
    $list->add(new SetAmbientLight(new Color(1.0, 1.0, 1.0), 0.3));
    $list->add(new SetDirectionalLight($sunDir, new Color(1.0, 1.0, 1.0), 2.0));
    $list->add(new DrawMesh('floor', 'floor', Mat4::translation(0.0, -0.05, -20.0)));
    $start = hrtime(true);
    if ($mode === 'hand') {
        $palettes = [];
        $models = [];
        foreach ($world->componentPool(PosePlayer::class) as $id => $player) {
            $palettes[] = SkinnedMeshData::packPalette(SkinnedMeshData::paletteFor($rig, $player->rawPose ?? [[], null], $names, $inverse));
            $models[] = $world->getComponent($id, Transform3D::class)->worldMatrix;
        }
        $index = $shared ? array_fill(0, count($models), 0) : array_keys($models);
        $unique = $shared ? [$palettes[0]] : $palettes;
        for ($i = 0; $i < PARTS; $i++) {
            $list->add(new DrawSkinnedMesh("p{$i}", 'sm' . ($i % 6), $models, $unique, $index));
        }
    } else {
        $world->render();
    }
    $built = hrtime(true);
    $renderer->renderToImage($list, 1280, 720, new Color(0.2, 0.25, 0.3));
    $end = hrtime(true);
    if ($f >= 8) {
        $buildMs[] = ($built - $start) / 1e6;
        $frameMs[] = ($end - $start) / 1e6;
        if ($renderer->gpuFrameTimeMs() >= 0.0) {
            $gpuMs[] = $renderer->gpuFrameTimeMs();
        }
    }
}

// Triangles the commands of the last frame ask for in the camera passes.
$triangles = 0;
$commands = 0;
foreach ($list->getCommands() as $cmd) {
    if ($cmd instanceof DrawSkinnedMesh) {
        $commands++;
        if (!$cmd->shadowOnly) {
            $triangles += (SkinnedMeshRegistry::packed($cmd->meshId)?->triangleCount() ?? 0) * count($cmd->models);
        }
    }
}
printf(
    "%-10s %-8s %s figures=%d | frame median %.1f ms (min %.1f, max %.1f), command build %.2f ms, GPU %.1f ms | commands %d, camera triangles %.2f M, culled instances %d\n",
    $mode,
    $shared ? 'shared' : 'distinct',
    adapterName($ctx),
    $count,
    median($frameMs),
    min($frameMs),
    max($frameMs),
    median($buildMs),
    $gpuMs === [] ? -1.0 : median($gpuMs),
    $commands,
    $triangles / 1e6,
    $renderer->skinInstancesCulled(),
);
