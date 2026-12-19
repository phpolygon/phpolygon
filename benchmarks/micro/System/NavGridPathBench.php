<?php

declare(strict_types=1);

namespace PHPolygon\Benchmarks\Micro\System;

use PHPolygon\Math\Vec3;
use PHPolygon\Navigation\NavGrid;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * One NavGrid::findPath on a 192 x 192 m map at 0.5 m cells with about 100
 * rectangles in the way, between points that do not see each other.
 *
 * Run:
 *   vendor/bin/phpbench run benchmarks/micro/System/NavGridPathBench.php --report=aggregate
 */
final class NavGridPathBench
{
    private NavGrid $grid;

    /** @var list<array{Vec3, Vec3}> */
    private array $queries = [];

    private int $next = 0;

    /** @param array{distance: int} $params */
    public function setUp(array $params): void
    {
        $this->grid = new NavGrid(-96.0, -96.0, 96.0, 96.0, 0.5);
        $random = new Randomizer(new Mt19937(1));
        for ($i = 0; $i < 100; $i++) {
            $x = $random->getInt(-90, 85);
            $z = $random->getInt(-90, 85);
            $this->grid->blockArea($x, $z, $x + $random->getInt(2, 10), $z + $random->getInt(2, 8));
        }
        while (count($this->queries) < 100) {
            $from = new Vec3($random->getInt(-90, 90), 0.0, $random->getInt(-90, 90));
            $angle = $random->getInt(0, 628) / 100;
            $to = new Vec3($from->x + cos($angle) * $params['distance'], 0.0, $from->z + sin($angle) * $params['distance']);
            if ($this->grid->isWalkable($from) && $this->grid->isWalkable($to)
                && !$this->grid->lineWalkable($from, $to) && $this->grid->findPath($from, $to) !== null) {
                $this->queries[] = [$from, $to];
            }
        }
    }

    /**
     * @BeforeMethods("setUp")
     * @ParamProviders("distances")
     * @Revs(100)
     * @Iterations(5)
     */
    public function benchFindPath(): void
    {
        [$from, $to] = $this->queries[$this->next++ % 100];
        $this->grid->findPath($from, $to);
    }

    /** @return iterable<string, array{distance: int}> */
    public function distances(): iterable
    {
        yield '10 m' => ['distance' => 10];
        yield '30 m' => ['distance' => 30];
        yield '80 m' => ['distance' => 80];
    }
}
