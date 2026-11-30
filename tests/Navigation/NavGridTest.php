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

class NavGridTest extends TestCase
{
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
