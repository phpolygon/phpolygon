<?php

declare(strict_types=1);

/**
 * Main-thread cost per tick of NavPathService with 100 requesters on a
 * 192 x 192 m map at 0.5 m cells, plus what starting the workers and sending the
 * grid costs.
 *
 *   php benchmarks/nav-path-service.php [workers] [repath ticks] [ticks]
 *
 * workers 0 = inline, -1 = recommended. "repath ticks" = how long a requester
 * waits after its answer before it asks again (0 = at once). Every tick is
 * padded to 1/60 s, standing for the rest of the frame.
 */

require __DIR__ . '/../vendor/autoload.php';

use PHPolygon\Math\Vec3;
use PHPolygon\Navigation\NavGrid;
use PHPolygon\Navigation\NavPathService;
use Random\Engine\Mt19937;
use Random\Randomizer;

$workers = (int) ($argv[1] ?? -1);
$repath = (int) ($argv[2] ?? 30);
$ticks = (int) ($argv[3] ?? 600);

$random = new Randomizer(new Mt19937(1));
$grid = new NavGrid(-96.0, -96.0, 96.0, 96.0, 0.5);
for ($i = 0; $i < 100; $i++) {
    $x = $random->getInt(-90, 85);
    $z = $random->getInt(-90, 85);
    $grid->blockArea($x, $z, $x + $random->getInt(2, 10), $z + $random->getInt(2, 8));
}
$walkable = static function (?Vec3 $near = null) use ($grid, $random): Vec3 {
    do {
        $point = $near === null
            ? new Vec3($random->getInt(-90, 90), 0.0, $random->getInt(-90, 90))
            : new Vec3($near->x + $random->getInt(-40, 40), 0.0, $near->z + $random->getInt(-40, 40));
    } while (!$grid->isWalkable($point));

    return $point;
};
$queries = [];
for ($i = 0; $i < 1000; $i++) {
    $from = $walkable();
    $queries[] = [$from, $walkable($from)];
}

$t = hrtime(true);
$service = new NavPathService($grid, 2, $workers);
$service->start();
$startMs = (hrtime(true) - $t) / 1e6;

// A changed map: what the flush() that sends the grid out again costs this thread, against one that does not.
$flush = ['same' => [], 'changed' => []];
for ($i = 0; $i < 40; $i++) {
    $kind = $i % 2 === 0 ? 'same' : 'changed';
    if ($kind === 'changed') {
        $grid->blockArea(-96.0 + $i, -96.0, -95.5 + $i, -95.5);
    }
    // One short request per worker, so every worker is sent to.
    for ($w = 0; $w < 16; $w++) {
        $service->request("w$w", $queries[0][0], $queries[0][0]);
    }
    $t = hrtime(true);
    $service->flush();
    $flush[$kind][] = (hrtime(true) - $t) / 1e6;
    if (!$service->isThreaded()) {
        $flush[$kind][count($flush[$kind]) - 1] = 0.0; // inline flush() is the search itself
    }
    $service->tick();
    $service->tick();
}
sort($flush['same']);
sort($flush['changed']);

$before = $service->stats();
$wait = array_fill(0, 100, 0);
$next = 0;
$times = [];
$answered = 0;
for ($tick = 0; $tick < $ticks + 60; $tick++) {
    $frame = hrtime(true);
    foreach ($service->tick() as $key => $path) {
        $wait[(int) substr((string) $key, 1)] = $tick + $repath;
        $answered++;
    }
    for ($i = 0; $i < 100; $i++) {
        // The first round is spread over the repath interval.
        if ($tick >= $wait[$i] && $tick >= $i % max(1, $repath) && !$service->isPending("u$i")) {
            $service->request("u$i", ...$queries[$next++ % 1000]);
        }
    }
    $service->flush();
    if ($tick >= 60) {
        $times[] = (hrtime(true) - $frame) / 1e6;
    }
    while (hrtime(true) - $frame < 16_666_667) {
    }
}
$stats = $service->stats();
$stats['waits'] -= $before['waits'];
$stats['waitNanoseconds'] -= $before['waitNanoseconds'];
sort($times);
printf(
    "workers %d (%s), repath %d: per tick mean %.3f ms, median %.3f, p99 %.3f, max %.3f | %.1f answers/tick | waits %d (%.1f ms), fallbacks %d | start %.1f ms, flush of 16 requests %.2f ms, with a changed grid %.2f ms\n",
    $workers,
    $service->isThreaded() ? 'threaded' : 'inline',
    $repath,
    array_sum($times) / count($times),
    $times[intdiv(count($times), 2)],
    $times[(int) (count($times) * 0.99)],
    end($times),
    $answered / ($ticks + 60),
    $stats['waits'],
    $stats['waitNanoseconds'] / 1e6,
    $stats['fallbacks'],
    $startMs,
    $flush['same'][10],
    $flush['changed'][10],
);
$service->shutdown();
