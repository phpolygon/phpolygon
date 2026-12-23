<?php

declare(strict_types=1);

/**
 * OpaqueDrawOrderCache against OpaqueDrawOrder::sort() on the command lists of a camera that WALKS through a world:
 * the visible set (and with it the (material, mesh, moved) sequence) changes as entities enter and leave the view.
 * Pure PHP, no GPU: the lists come from Renderer3DSystem::renderCommands() with a NullRenderer3D.
 *
 *   BENCH_ROOT=<engine checkout> php benchmarks/order-cache-walk.php [entities] [frames] [step_m] [motion 0|1]
 *
 * Prints the mean and median microseconds of the cached sort and of the plain sort of the same lists (both run on every
 * frame, the order alternating every frame so neither gets the warm CPU cache) and checks that they agree.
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
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\NullRenderer3D;
use PHPolygon\Rendering\OpaqueDrawOrder;
use PHPolygon\Rendering\OpaqueDrawOrderCache;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\System\Renderer3DSystem;
use PHPolygon\System\Transform3DSystem;

$root = getenv('BENCH_ROOT') ?: dirname(__DIR__);
require $root . '/vendor/autoload.php';

$entities = (int) ($argv[1] ?? 3000);
$frames = (int) ($argv[2] ?? 600);
$step = (float) ($argv[3] ?? 0.1);
$motion = ($argv[4] ?? '0') === '1';

$meshCount = 40;
$matCount = 12;
for ($i = 0; $i < $meshCount; $i++) {
    MeshRegistry::register("wm{$i}", BoxMesh::generate(2.0 + $i * 0.1, 3.0 + ($i % 5), 2.0 + $i * 0.05));
}
for ($i = 0; $i < $matCount; $i++) {
    MaterialRegistry::register("wmat{$i}", new Material(albedo: new Color(0.2 + $i * 0.05, 0.5, 0.3), useEnvironmentMap: false));
}

$list = new RenderCommandList();
$world = new World();
$transformSystem = new Transform3DSystem();
$world->addSystem($transformSystem);
$system = new Renderer3DSystem(new NullRenderer3D(), $list);
$world->addSystem($system);
$sun = $world->createEntity();
$world->attachComponent($sun->id, new Transform3D(new Vec3(0.0, 10.0, 0.0), Quaternion::identity(), new Vec3(1.0, 1.0, 1.0)));
$world->attachComponent($sun->id, new DirectionalLight(new Vec3(-0.5, -1.0, -0.3), new Color(1.0, 1.0, 1.0), 1.0));

mt_srand(11);
for ($i = 0; $i < $entities; $i++) {
    $e = $world->createEntity();
    // A 120 m wide, 600 m long field the camera walks along.
    $world->attachComponent($e->id, new Transform3D(
        new Vec3(mt_rand(-6000, 6000) / 100, mt_rand(0, 600) / 100, mt_rand(0, 60000) / 100),
        Quaternion::identity(),
        new Vec3(1.0, 1.0, 1.0),
    ));
    // Half of them single draws (not batchable), half batched per mesh + material after culling.
    $world->attachComponent($e->id, new MeshRenderer('wm' . ($i % $meshCount), 'wmat' . (intdiv($i, 3) % $matCount), true, true, false, $i % 2 === 0));
}
$world->update(0.016);
$transformSystem->update($world, 0.016);

$reflect = new ReflectionMethod($system, 'renderCommands');
$cache = new OpaqueDrawOrderCache();
$cachedUs = [];
$plainUs = [];
$draws = [];
for ($f = 0; $f < $frames; $f++) {
    $eye = new Vec3(0.0, 4.0, 5.0 + $f * $step);
    $list->clear();
    $list->add(new SetCamera(Mat4::lookAt($eye, $eye->add(new Vec3(0.0, -0.05, 1.0)), new Vec3(0.0, 1.0, 0.0)), Mat4::perspective(deg2rad(60.0), 16 / 9, 0.1, 150.0)));
    $reflect->invoke($system, $world);
    $commands = $list->getCommands();

    $t = [];
    $out = [];
    foreach ($f % 2 === 0 ? ['cache', 'plain'] : ['plain', 'cache'] as $which) {
        $reactive = false;
        $t0 = hrtime(true);
        $out[$which] = $which === 'cache' ? $cache->sort($commands, $motion, $reactive) : OpaqueDrawOrder::sort($commands, $motion, $reactive);
        $t[$which] = (hrtime(true) - $t0) / 1000.0;
    }
    foreach ($out['plain'] as $i => $tuple) {
        if ($tuple[2] !== $out['cache'][$i][2]) {
            fwrite(STDERR, "ORDER DIFFERS at frame {$f}, draw {$i}\n");
            exit(1);
        }
    }
    if ($f < 20) {
        continue; // warm-up
    }
    $plainUs[] = $t['plain'];
    $cachedUs[] = $t['cache'];
    $draws[] = count($commands);
}
$mean = static fn (array $v): float => $v === [] ? 0.0 : array_sum($v) / count($v);
$median = static function (array $v): float {
    sort($v);

    return $v === [] ? 0.0 : $v[intdiv(count($v), 2)];
};
printf("entities=%d frames=%d step=%.2f m motion=%s: %.0f draws/frame on average, orders identical\n", $entities, count($plainUs), $step, $motion ? 'on' : 'off', $mean($draws));
printf("  cached (memo) sort: mean %.0f us, median %.0f us\n", $mean($cachedUs), $median($cachedUs));
printf("  plain sort:         mean %.0f us, median %.0f us\n", $mean($plainUs), $median($plainUs));
