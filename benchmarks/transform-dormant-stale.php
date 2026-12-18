<?php

declare(strict_types=1);

/**
 * Transform3DSystem::update() cost in a streamed world: a large part of the entities sleeps (dormant) and
 * was written to while asleep, so the system keeps it in its "stale dormant" set until it wakes. A few
 * movers keep ticking. The per-tick cost must not grow with the number of sleepers.
 *
 *   php -d memory_limit=-1 benchmarks/transform-dormant-stale.php [entities=30000] [sleepers=20000] [movers=100] [ticks=300]
 *
 * Prints median / p95 ms per update() and the work counters of the last tick. Headless, CPU only.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;
use PHPolygon\System\Transform3DSystem;

$entities = (int) ($argv[1] ?? 30000);
$sleepers = min($entities, (int) ($argv[2] ?? 20000));
$movers = min($entities - $sleepers, (int) ($argv[3] ?? 100));
$ticks = (int) ($argv[4] ?? 300);

$world = new World();
$system = new Transform3DSystem();
$ids = [];
for ($i = 0; $i < $entities; $i++) {
    $ids[] = $world->createEntity()->attach(new Transform3D(new Vec3((float) ($i % 500), 0.0, (float) intdiv($i, 500))))->id;
}
$system->update($world, 1.0 / 60.0);

// Put the sleepers to sleep, write to them while asleep, let the system see it once.
for ($i = 0; $i < $sleepers; $i++) {
    $world->setEntityDormant($ids[$i], true);
}
for ($i = 0; $i < $sleepers; $i++) {
    $world->getComponent($ids[$i], Transform3D::class)->position = new Vec3(1.0, 2.0, (float) $i);
}
$system->update($world, 1.0 / 60.0);

$moverIds = array_slice($ids, $entities - $movers);
$samples = [];
for ($t = 0; $t < $ticks; $t++) {
    foreach ($moverIds as $k => $id) {
        $world->getComponent($id, Transform3D::class)->position = new Vec3((float) $k, sin($t * 0.1), 0.0);
    }
    $t0 = hrtime(true);
    $system->update($world, 1.0 / 60.0);
    $samples[] = (hrtime(true) - $t0) / 1e6;
}
sort($samples);
printf(
    "entities=%d sleepers=%d movers=%d ticks=%d  median %.3f ms  p95 %.3f ms  stats %s\n",
    $entities,
    $sleepers,
    $movers,
    $ticks,
    $samples[intdiv(count($samples), 2)],
    $samples[(int) (count($samples) * 0.95)],
    json_encode($system->tickStats()),
);
