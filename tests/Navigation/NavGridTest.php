<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Navigation;

use PHPolygon\Component\BoxCollider3D;
use PHPolygon\Component\CharacterController3D;
use PHPolygon\Component\NavMeshAgent;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;
use PHPolygon\Navigation\NavGrid;
use PHPolygon\System\NavigationSystem;
use PHPolygon\System\Physics3DSystem;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

class NavGridTest extends TestCase
{
    private const float CROWDED_LENGTH = 2087.46;

    public function testOpenGroundIsAStraightLine(): void
    {
        $grid = new NavGrid(-10.0, -10.0, 10.0, 10.0);

        $path = $grid->findPath(new Vec3(-5.0, 1.0, -5.0), new Vec3(5.0, 1.0, 5.0));

        $this->assertNotNull($path);
        $this->assertCount(2, $path);
        $this->assertSame(0.0, $path[1]->y);
    }

    public function testPathGoesAroundAWallAndKeepsTheAgentRadius(): void
    {
        $world = $this->wallWorld();
        $grid = new NavGrid(-15.0, -15.0, 15.0, 15.0);
        $grid->blockColliders($world, agentRadius: 0.4);

        $path = $grid->findPath(new Vec3(0.0, 0.0, -8.0), new Vec3(0.0, 0.0, 8.0));

        $this->assertNotNull($path);
        $this->assertLessThan(8, count($path), 'only corners remain');
        for ($i = 1; $i < count($path); $i++) {
            $this->assertTrue($grid->lineWalkable($path[$i - 1], $path[$i]));
        }
        // The wall spans x -6..6 and z -1..1; grown by the radius it stays untouched.
        $this->assertFalse($grid->isWalkable(new Vec3(6.2, 0.0, 0.0)));
        $this->assertFalse($grid->isWalkable(new Vec3(0.0, 0.0, 1.2)));
    }

    public function testFloorSlabsAndOverheadBoxesDoNotBlock(): void
    {
        $world = new World();
        $this->box($world, new Vec3(0.0, -0.5, 0.0), new Vec3(20.0, 1.0, 20.0));
        $this->box($world, new Vec3(0.0, 3.0, 0.0), new Vec3(20.0, 0.5, 20.0));
        $grid = new NavGrid(-10.0, -10.0, 10.0, 10.0);
        $grid->blockColliders($world);

        $this->assertTrue($grid->isWalkable(new Vec3(0.0, 0.0, 0.0)));
    }

    public function testEnclosedGoalHasNoPathAndBlockedGoalSnapsNearby(): void
    {
        $grid = new NavGrid(-10.0, -10.0, 10.0, 10.0);
        $grid->blockArea(-10.0, -0.5, 10.0, 0.5);
        $this->assertNull($grid->findPath(new Vec3(0.0, 0.0, -5.0), new Vec3(0.0, 0.0, 5.0)));

        $path = $grid->findPath(new Vec3(0.0, 0.0, -5.0), new Vec3(0.0, 0.0, -0.3));
        $this->assertNotNull($path);
        $this->assertTrue($grid->isWalkable($path[count($path) - 1]));
    }

    public function testPathsOnACrowdedMapStayWalkableAndShort(): void
    {
        $grid = $this->crowdedGrid(1);
        $random = new Randomizer(new Mt19937(2));
        $total = 0.0;
        $found = 0;
        while ($found < 60) {
            $from = new Vec3($random->getInt(-30, 30), 0.0, $random->getInt(-30, 30));
            $to = new Vec3($random->getInt(-30, 30), 0.0, $random->getInt(-30, 30));
            if (!$grid->isWalkable($from) || !$grid->isWalkable($to)) {
                continue;
            }
            $path = $grid->findPath($from, $to);
            if ($path === null) {
                continue;
            }
            $found++;
            for ($i = 1; $i < count($path); $i++) {
                $this->assertTrue($grid->lineWalkable($path[$i - 1], $path[$i]), 'every segment is walkable');
                $total += hypot($path[$i]->x - $path[$i - 1]->x, $path[$i]->z - $path[$i - 1]->z);
            }
            $this->assertEquals($path, $grid->findPath($from, $to), 'the same question gets the same answer');
        }

        // Total of the 60 paths as the straightforward furthest-visible-cell smoothing gives it.
        $this->assertLessThan(self::CROWDED_LENGTH * 1.01, $total);
    }

    public function testThereIsAPathExactlyWhenTheCellsAreConnected(): void
    {
        for ($seed = 1; $seed <= 8; $seed++) {
            $grid = $this->crowdedGrid($seed, 120);
            $random = new Randomizer(new Mt19937($seed));
            // The same grid answers many questions, so what it remembers from one must not spoil the next.
            for ($n = 0; $n < 40; $n++) {
                $from = new Vec3($random->getInt(-31, 30) + 0.25, 0.0, $random->getInt(-31, 30) + 0.25);
                $to = new Vec3($random->getInt(-31, 30) + 0.25, 0.0, $random->getInt(-31, 30) + 0.25);
                if (!$grid->isWalkable($from) || !$grid->isWalkable($to) || $grid->lineWalkable($from, $to)) {
                    continue;
                }
                $this->assertSame(
                    $this->connected($grid, $from, $to),
                    $grid->findPath($from, $to) !== null,
                    "seed $seed, from {$from->x}/{$from->z} to {$to->x}/{$to->z}",
                );
            }
        }
    }

    public function testBlockingAfterASearchIsSeen(): void
    {
        $grid = new NavGrid(-10.0, -10.0, 10.0, 10.0);
        $grid->blockArea(-10.0, -0.5, 6.0, 0.5);
        $grid->blockArea(-10.0, 5.0, 10.0, 6.0);
        $from = new Vec3(0.0, 0.0, -5.0);
        $to = new Vec3(0.0, 0.0, 3.0);

        $this->assertNotNull($grid->findPath($from, $to));
        $this->assertNull($grid->findPath($from, new Vec3(0.0, 0.0, 8.0)));

        $grid->blockArea(6.0, -0.5, 10.0, 0.5);

        $this->assertNull($grid->findPath($from, $to));
        $this->assertNull($grid->findPath($from, $to));
        $this->assertNotNull($grid->findPath($to, new Vec3(8.0, 0.0, 3.0)));
    }

    public function testAWalledInGoalIsRefusedOnALargeMapAndItsNeighboursStayReachable(): void
    {
        $grid = new NavGrid(-64.0, -64.0, 64.0, 64.0);
        $grid->blockArea(20.0, 20.0, 30.0, 21.0);
        $grid->blockArea(20.0, 29.0, 30.0, 30.0);
        $grid->blockArea(20.0, 20.0, 21.0, 30.0);
        $grid->blockArea(29.0, 20.0, 30.0, 30.0);
        $outside = new Vec3(-50.0, 0.0, -50.0);
        $inside = new Vec3(25.0, 0.0, 25.0);

        $this->assertNull($grid->findPath($outside, $inside));
        $this->assertNull($grid->findPath($inside, $outside));
        $this->assertNotNull($grid->findPath($outside, new Vec3(35.0, 0.0, 25.0)));
        $this->assertNotNull($grid->findPath($inside, new Vec3(27.0, 0.0, 27.0)));
    }

    public function testAgentWithControllerWalksThePathAroundTheWall(): void
    {
        $world = $this->wallWorld();
        $grid = new NavGrid(-15.0, -15.0, 15.0, 15.0);
        $grid->blockColliders($world, agentRadius: 0.6);
        $world->addSystem(new NavigationSystem());
        $world->addSystem(new Physics3DSystem());

        $agent = new NavMeshAgent(speed: 4.0, stoppingDistance: 0.3);
        $agent->useCharacterController = true;
        $walker = $world->createEntity();
        $walker->attach(new Transform3D(new Vec3(0.0, 0.9, -8.0)))
            ->attach(new CharacterController3D())
            ->attach($agent);
        $path = $grid->findPath(new Vec3(0.0, 0.0, -8.0), new Vec3(0.0, 0.0, 8.0));
        $this->assertNotNull($path);
        $agent->followPath($path);

        for ($i = 0; $i < 600 && !$agent->hasArrived(); $i++) {
            $world->update(1.0 / 60.0);
        }

        $this->assertTrue($agent->hasArrived(), 'arrived within ten seconds');
        $this->assertEqualsWithDelta(8.0, $walker->get(Transform3D::class)->position->z, 0.5);
    }

    /** 64 x 64 m with random rectangles, the same for the same seed. */
    private function crowdedGrid(int $seed, int $rectangles = 60): NavGrid
    {
        $grid = new NavGrid(-32.0, -32.0, 32.0, 32.0);
        $random = new Randomizer(new Mt19937($seed));
        for ($i = 0; $i < $rectangles; $i++) {
            $x = $random->getInt(-30, 24);
            $z = $random->getInt(-30, 24);
            $grid->blockArea($x, $z, $x + $random->getInt(1, 8), $z + $random->getInt(1, 6));
        }

        return $grid;
    }

    /** Flood fill over cell centres; a diagonal step needs both side cells, so four neighbours suffice. */
    private function connected(NavGrid $grid, Vec3 $from, Vec3 $to): bool
    {
        $column = static fn(Vec3 $p): int => (int) floor(($p->x - $grid->minX) / $grid->cellSize);
        $row = static fn(Vec3 $p): int => (int) floor(($p->z - $grid->minZ) / $grid->cellSize);
        [$goalColumn, $goalRow] = [$column($to), $row($to)];
        $open = [[$column($from), $row($from)]];
        $seen = [];
        while ($open !== []) {
            [$x, $y] = array_pop($open);
            if ($x === $goalColumn && $y === $goalRow) {
                return true;
            }
            foreach ([[1, 0], [-1, 0], [0, 1], [0, -1]] as [$dc, $dr]) {
                $c = $x + $dc;
                $r = $y + $dr;
                $centre = new Vec3($grid->minX + ($c + 0.5) * $grid->cellSize, 0.0, $grid->minZ + ($r + 0.5) * $grid->cellSize);
                if (!isset($seen["$c:$r"]) && $grid->isWalkable($centre)) {
                    $seen["$c:$r"] = true;
                    $open[] = [$c, $r];
                }
            }
        }

        return false;
    }

    private function wallWorld(): World
    {
        $world = new World();
        $this->box($world, new Vec3(0.0, -0.5, 0.0), new Vec3(30.0, 1.0, 30.0));
        $this->box($world, new Vec3(0.0, 1.5, 0.0), new Vec3(12.0, 3.0, 2.0));
        return $world;
    }

    private function box(World $world, Vec3 $centre, Vec3 $size): void
    {
        $world->createEntity()
            ->attach(new Transform3D($centre))
            ->attach(new BoxCollider3D(size: $size));
    }
}
