<?php

declare(strict_types=1);

/**
 * Main-thread cost of Tactics\TacticalPlanner: inline against worker threads.
 * Usage: php benchmarks/tactical-planner.php [boxes=150] [workers=-1]
 */

use PHPolygon\Math\Rng;
use PHPolygon\Math\Vec3;
use PHPolygon\Navigation\NavGrid;
use PHPolygon\Tactics\SightBoxes;
use PHPolygon\Tactics\TacticalLimits;
use PHPolygon\Tactics\TacticalMember;
use PHPolygon\Tactics\TacticalPlanner;
use PHPolygon\Tactics\TacticalQuery;
use PHPolygon\Tactics\TacticalRole;

require __DIR__ . '/../vendor/autoload.php';

$boxCount = (int) ($argv[1] ?? 150);
$workers = (int) ($argv[2] ?? -1);

$rng = new Rng(1);
$grid = new NavGrid(-60.0, -60.0, 60.0, 60.0);
$boxes = new SightBoxes();
for ($i = 0; $i < $boxCount; $i++) {
    $x = $rng->floatRange(-55.0, 55.0);
    $z = $rng->floatRange(-55.0, 55.0);
    $w = $rng->floatRange(0.5, 2.0);
    $d = $rng->floatRange(0.5, 2.0);
    $boxes->add(new Vec3($x - $w, 0.0, $z - $d), new Vec3($x + $w, 3.0, $z + $d));
    $grid->blockArea($x - $w, $z - $d, $x + $w, $z + $d);
}
$query = static fn(int $seed): TacticalQuery => new TacticalQuery(
    members: array_map(
        static fn(int $i): TacticalMember => new TacticalMember("m{$i}", new Vec3($i * 1.5, 0.0, 25.0), [
            TacticalRole::Cover, TacticalRole::Cover, TacticalRole::Flank, TacticalRole::Ambush,
        ][$i % 4]),
        range(0, 3),
    ),
    threats: [new Vec3(0.0, 0.0, 0.0), new Vec3(3.0, 0.0, -2.0), new Vec3(-3.0, 0.0, -2.0), new Vec3(0.0, 0.0, -4.0)],
    seed: $seed,
    limits: new TacticalLimits(minDistance: 10.0, hidden: false),
);

foreach (['inline' => 0, 'threaded' => $workers] as $name => $count) {
    $planner = new TacticalPlanner($grid, $boxes, delayTicks: 4, workers: $count);
    $planner->start();
    $times = [];
    for ($tick = 0; $tick < 400; $tick++) {
        $started = hrtime(true);
        if ($tick % 15 === 0) {
            $planner->request('squad', $query($tick + 1));
        }
        $planner->tick();
        $planner->flush();
        $times[] = (hrtime(true) - $started) / 1e6;
        // The rest of a 60 Hz frame.
        $until = $started + 16_000_000;
        while (hrtime(true) < $until) {
        }
    }
    sort($times);
    printf(
        "%-8s mean %.3f ms, p99 %.2f ms, worst %.2f ms per tick, waits %d, fallbacks %d\n",
        $name,
        array_sum($times) / count($times),
        $times[(int) (count($times) * 0.99)],
        $times[count($times) - 1],
        $planner->stats()['waits'],
        $planner->stats()['fallbacks'],
    );
    $planner->shutdown();
}
