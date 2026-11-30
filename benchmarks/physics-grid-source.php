<?php

declare(strict_types=1);

/**
 * Cost of the character controller with a CellColliderGrid as collider source, at the density of baked city cells.
 *
 *   php -d memory_limit=2G benchmarks/physics-grid-source.php
 *
 * Nine active cells of 256 m (a 3 x 3 window), each with a terrain triangle field (5,400 triangles, the largest package measured
 * in a headless run of a real city) and 138 boxes (the most boxes in one package). A player walks 100 m at 5 m/s at 60 Hz.
 * Reports the physics tick (`world->update`) in microseconds: steady (region cached), every tick with a grid revision bump (the
 * region and its BVH are rebuilt every tick: cells streaming in at one change per frame), and the ECS-only baseline.
 */

require __DIR__ . '/../vendor/autoload.php';

use PHPolygon\Component\CharacterController3D;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;
use PHPolygon\Physics\CellColliderGrid;
use PHPolygon\System\Physics3DSystem;

function terrain(float $x, float $z): float
{
    return 1.5 * sin($x / 23.0) * cos($z / 31.0);
}

/** @return list<array<int, float>> */
function terrainCell(float $ox, float $oz, int $quads): array
{
    $size = 256.0 / $quads;
    $out = [];
    for ($j = 0; $j < $quads; $j++) {
        for ($i = 0; $i < $quads; $i++) {
            $x0 = $ox + $i * $size;
            $z0 = $oz + $j * $size;
            $x1 = $x0 + $size;
            $z1 = $z0 + $size;
            // normal up: (a, d, c), (a, c, b)
            $out[] = [$x0, terrain($x0, $z0), $z0, $x0, terrain($x0, $z1), $z1, $x1, terrain($x1, $z1), $z1];
            $out[] = [$x0, terrain($x0, $z0), $z0, $x1, terrain($x1, $z1), $z1, $x1, terrain($x1, $z0), $z0];
        }
    }

    return $out;
}

function percentile(array $v, float $p): float
{
    sort($v);

    return $v[(int) min(count($v) - 1, floor($p * count($v)))];
}

function run(string $label, bool $useGrid, bool $bumpEveryTick, bool $prepare = false): void
{
    $world = new World();
    $physics = new Physics3DSystem(new Vec3(0.0, -20.0, 0.0), groundPlaneY: -500.0);
    $grid = new CellColliderGrid();
    if ($useGrid) {
        mt_srand(11);
        $names = [];
        for ($cz = 0; $cz < 3; $cz++) {
            for ($cx = 0; $cx < 3; $cx++) {
                $name = "{$cx}:{$cz}";
                $names[] = $name;
                $boxes = [];
                for ($b = 0; $b < 138; $b++) {
                    $x = $cx * 256.0 + mt_rand(0, 2400) / 10;
                    $z = $cz * 256.0 + mt_rand(0, 2400) / 10;
                    $boxes[] = [$b, $x, 3.0, $z, $x + mt_rand(20, 120) / 10, 12.0, $z + mt_rand(20, 120) / 10];
                }
                $grid->add($name, CellColliderGrid::packBoxes($boxes));
                $grid->addTriangles($name, CellColliderGrid::packTriangles(terrainCell($cx * 256.0, $cz * 256.0, 52)));
                if ($prepare) {
                    $grid->prepare($name);
                }
            }
        }
        $grid->setActive($names);
        $physics->setColliderSource($grid);
    }
    $world->addSystem($physics);
    $player = new Transform3D(position: new Vec3(300.0, terrain(300.0, 300.0) + 0.9, 300.0));
    $controller = new CharacterController3D(1.8, 0.3, 0.65);
    $controller->isGrounded = true;
    $world->createEntity()->attach($player)->attach($controller);
    for ($i = 0; $i < 30; $i++) {
        $world->update(1.0 / 60.0);
    }

    $times = [];
    $n = (int) (100.0 / 5.0 * 60.0);
    for ($i = 0; $i < $n; $i++) {
        $player->position = $player->position->add(new Vec3(5.0 / 60.0, 0.0, 0.0));
        if ($bumpEveryTick) {
            $grid->add('bump', CellColliderGrid::packBoxes([]));
        }
        $t = hrtime(true);
        $world->update(1.0 / 60.0);
        $times[] = (hrtime(true) - $t) / 1000.0;
    }
    printf("%-46s median %8.1f us  p90 %8.1f  p99 %8.1f  max %9.1f  (n=%d)\n", $label, percentile($times, 0.5), percentile($times, 0.9), percentile($times, 0.99), max($times), count($times));
}

echo 'PHP ', PHP_VERSION, ' ', date('Y-m-d'), "\n";
run('ECS only, no grid (baseline)', false, false);
run('grid source, region cached', true, false);
run('grid source, region cached, cells prepare()d', true, false, true);
run('grid source, revision bump every tick', true, true);
