<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPolygon\Component\CharacterController3D;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;
use PHPolygon\Physics\CellColliderGrid;
use PHPolygon\Physics\GroundProbe;
use PHPolygon\System\Physics3DSystem;

/**
 * The character controller on a streamed world: boxes and triangles of a CellColliderGrid as the collider source, with the
 * step-up, ramp, snap-down, push-out and void-guard behaviour a streamed walker needs.
 */
final class Physics3DColliderSourceTest extends TestCase
{
    private const float STEP_HEIGHT = 0.65;
    private const float WALK = 5.0;
    private const float HALF = 0.9;
    private const float RADIUS = 0.3;

    private World $world;
    private Physics3DSystem $physics;
    private CellColliderGrid $grid;
    private Transform3D $player;
    private CharacterController3D $controller;

    /** Cell name => [boxes (id, min xyz, max xyz), triangles (nine floats)]. */
    private function scene(float $planeY = -500.0, bool $voidGuard = false, float $startX = -2.0, float $startY = self::HALF): void
    {
        $this->active = [];
        $this->world = new World();
        $this->physics = new Physics3DSystem(new Vec3(0.0, -20.0, 0.0), groundPlaneY: $planeY);
        $this->grid = new CellColliderGrid();
        $this->physics->setColliderSource($this->grid);
        $this->physics->setVoidGuard($voidGuard);
        $this->world->addSystem($this->physics);

        $this->player = new Transform3D(position: new Vec3($startX, $startY, 0.0));
        $this->controller = new CharacterController3D(height: 1.8, radius: self::RADIUS, stepHeight: self::STEP_HEIGHT);
        $this->controller->isGrounded = true;
        $this->world->createEntity()->attach($this->player)->attach($this->controller);
    }

    /**
     * @param list<array{0: int, 1: float, 2: float, 3: float, 4: float, 5: float, 6: float}> $boxes
     * @param list<array<int, float>> $triangles
     */
    private function cell(string $name, array $boxes = [], array $triangles = [], bool $active = true): void
    {
        $this->grid->add($name, CellColliderGrid::packBoxes($boxes));
        $this->grid->addTriangles($name, CellColliderGrid::packTriangles($triangles));
        if ($active) {
            $this->active[$name] = true;
            $this->grid->setActive(array_keys($this->active));
        }
    }

    /** @var array<string, true> */
    private array $active = [];

    private function activate(string ...$names): void
    {
        $this->active = array_fill_keys($names, true);
        $this->grid->setActive($names);
    }

    private function feet(): float
    {
        return $this->player->position->y - self::HALF;
    }

    private function walkFrame(float $hz, float $speed): void
    {
        $dt = 1.0 / $hz;
        $this->player->position = $this->player->position->add(new Vec3($speed * $dt, 0.0, 0.0));
        $this->world->update($dt);
    }

    /** @return list<float> feet height per frame */
    private function walk(float $hz, float $speed, float $seconds): array
    {
        $trace = [];
        for ($i = 0, $n = (int) ($seconds * $hz); $i < $n; $i++) {
            $this->walkFrame($hz, $speed);
            $trace[] = $this->feet();
        }

        return $trace;
    }

    private function tick(int $n, float $dt = 1.0 / 60.0): void
    {
        for ($i = 0; $i < $n; $i++) {
            $this->world->update($dt);
        }
    }

    // ---- geometry helpers (same windings as the mesh-collider tests) -------------

    /** @return list<array<int, float>> level quad, normal up */
    private static function quad(float $x0, float $x1, float $y, float $z0, float $z1): array
    {
        return [[$x0, $y, $z0, $x0, $y, $z1, $x1, $y, $z1], [$x0, $y, $z0, $x1, $y, $z1, $x1, $y, $z0]];
    }

    /** @return list<array<int, float>> upright quad at x, normal toward -X */
    private static function wallX(float $x, float $y0, float $y1, float $z0 = -20.0, float $z1 = 20.0): array
    {
        return [[$x, $y0, $z0, $x, $y0, $z1, $x, $y1, $z1], [$x, $y0, $z0, $x, $y1, $z1, $x, $y1, $z0]];
    }

    // ---- boxes ---------------------------------------------------------------------

    public function testACharacterLandsOnAGridBoxAndStandsOnIt(): void
    {
        $this->scene(startY: 3.0);
        $this->cell('a', [[7, -20.0, -1.0, -20.0, 20.0, 0.0, 20.0]]);

        $this->tick(120);

        $this->assertEqualsWithDelta(0.0, $this->feet(), 1e-6);
        $this->assertTrue($this->controller->isGrounded);
        $this->assertSame(Physics3DSystem::GRID_BOX_ENTITY_BASE - 7, $this->controller->groundEntityId);
        $this->assertNull(GroundProbe::under($this->world, $this->controller), 'a grid collider is ground without an entity to name');
    }

    /** @return iterable<string, array{float, float}> */
    public static function ledgeRates(): iterable
    {
        foreach ([[0.30, 30.0], [0.30, 144.0], [0.64, 60.0]] as [$edge, $hz]) {
            yield sprintf('%.2f m at %d Hz', $edge, $hz) => [$edge, $hz];
        }
    }

    #[DataProvider('ledgeRates')]
    public function testABoxEdgeWithinTheStepHeightIsWalkedUp(float $edge, float $hz): void
    {
        $this->scene();
        $this->cell('a', [[1, -20.0, -1.0, -20.0, 20.0, 0.0, 20.0], [2, 0.0, 0.0, -20.0, 20.0, $edge, 20.0]]);

        $trace = $this->walk($hz, self::WALK, 1.5);

        $this->assertGreaterThan(0.5, $this->player->position->x);
        $this->assertEqualsWithDelta($edge, $this->feet(), 1e-6);
        $this->assertTrue($this->controller->isGrounded);
        $this->assertLessThanOrEqual($edge + 1e-6, max($trace), 'overshoot');
    }

    public function testABoxAboveTheStepHeightStaysAWall(): void
    {
        $this->scene();
        $this->cell('a', [[1, -20.0, -1.0, -20.0, 20.0, 0.0, 20.0], [2, 0.0, 0.0, -20.0, 20.0, 0.66, 20.0]]);

        $this->walk(60.0, self::WALK, 1.5);

        $this->assertLessThanOrEqual(-self::RADIUS + 0.01, $this->player->position->x);
        $this->assertEqualsWithDelta(0.0, $this->feet(), 1e-6);
    }

    public function testAStaircaseOfBoxesIsClimbedFloorByFloor(): void
    {
        $this->scene();
        $boxes = [[1, -20.0, -1.0, -20.0, 40.0, 0.0, 20.0]];
        for ($i = 0; $i < 12; $i++) {
            $boxes[] = [10 + $i, $i * 0.3, 0.0, -20.0, 40.0, ($i + 1) * 0.18, 20.0];
        }
        $this->cell('a', $boxes);

        $trace = $this->walk(60.0, self::WALK, 3.5);

        $this->assertEqualsWithDelta(12 * 0.18, $this->feet(), 1e-6);
        $this->assertLessThanOrEqual(12 * 0.18 + 1e-6, max($trace));
    }

    // ---- triangles -----------------------------------------------------------------

    /** @return iterable<string, array{float, float, float}> */
    public static function stairs(): iterable
    {
        foreach ([[0.16, 0.30], [0.18, 0.28], [0.25, 0.30]] as [$rise, $run]) {
            foreach ([30.0, 60.0, 144.0] as $hz) {
                yield sprintf('%.2f/%.2f at %d Hz', $rise, $run, $hz) => [$rise, $run, $hz];
            }
        }
    }

    #[DataProvider('stairs')]
    public function testAStaircaseOfTrianglesIsClimbed(float $rise, float $run, float $hz): void
    {
        $this->scene();
        $steps = 8;
        $tris = self::quad(-20.0, 0.0, 0.0, -20.0, 20.0);
        for ($i = 0; $i < $steps; $i++) {
            $y = ($i + 1) * $rise;
            $tris = [...$tris, ...self::wallX($i * $run, $y - $rise, $y), ...self::quad($i * $run, ($i + 1) * $run, $y, -20.0, 20.0)];
        }
        $top = $steps * $rise;
        $this->cell('a', [], [...$tris, ...self::quad($steps * $run, 20.0, $top, -20.0, 20.0)]);

        $trace = $this->walk($hz, self::WALK, 4.0);

        $this->assertEqualsWithDelta($top, $this->feet(), 1e-6);
        $this->assertLessThanOrEqual($top + 1e-6, max($trace), 'shot over the top');
    }

    /** @return iterable<string, array{float}> */
    public static function slopes(): iterable
    {
        foreach ([10.0, 25.0, 40.0] as $deg) {
            yield sprintf('%d degrees', $deg) => [$deg];
        }
    }

    #[DataProvider('slopes')]
    public function testARampOfTrianglesIsWalkedWithoutALift(float $deg): void
    {
        $this->scene();
        $slope = tan(deg2rad($deg));
        $this->cell('a', [], [
            ...self::quad(-20.0, 0.0, 0.0, -20.0, 20.0),
            [0, 0, -20, 0, 0, 20, 10, 10 * $slope, 20],
            [0, 0, -20, 10, 10 * $slope, 20, 10, 10 * $slope, -20],
        ]);

        $trace = $this->walk(60.0, self::WALK, 1.5);

        $limit = max(0.02, 3.0 * self::WALK / 60.0 * $slope);
        for ($i = 1, $n = count($trace); $i < $n; $i++) {
            $this->assertLessThanOrEqual($limit, $trace[$i] - $trace[$i - 1], "frame {$i}");
        }
        $this->assertGreaterThan(1.0, $this->player->position->x);
    }

    public function testALongRampClimbsMoreThanEightMetresAcrossStreamedCells(): void
    {
        // A 30 degree ramp, 24 m of run = 13.9 m of rise, cut into three cells of 8 m: the walk crosses two cell borders.
        $this->scene();
        $slope = tan(deg2rad(30.0));
        $names = [];
        $this->cell('flat', [], self::quad(-20.0, 0.0, 0.0, -20.0, 20.0));
        for ($i = 0; $i < 3; $i++) {
            $x0 = $i * 8.0;
            $x1 = $x0 + 8.0;
            $names[] = "ramp{$i}";
            $this->cell("ramp{$i}", [], [
                [$x0, $x0 * $slope, -20, $x0, $x0 * $slope, 20, $x1, $x1 * $slope, 20],
                [$x0, $x0 * $slope, -20, $x1, $x1 * $slope, 20, $x1, $x1 * $slope, -20],
            ]);
        }
        $this->cell('top', [], self::quad(24.0, 60.0, 24.0 * $slope, -20.0, 20.0));
        $this->activate(...['flat', ...$names, 'top']);

        $trace = $this->walk(60.0, self::WALK, 9.0);

        $this->assertGreaterThan(8.0, $this->feet(), 'climbed more than 8 m');
        $this->assertEqualsWithDelta(24.0 * $slope, $this->feet(), 1e-6, 'stands on the plateau');
        $this->assertTrue($this->controller->isGrounded);
        $limit = 3.0 * self::WALK / 60.0 * $slope;
        for ($i = 1, $n = count($trace); $i < $n; $i++) {
            $this->assertLessThanOrEqual($limit, $trace[$i] - $trace[$i - 1], "frame {$i}: lifted");
        }
    }

    public function testASteepRampIsAWall(): void
    {
        $this->scene();
        $slope = tan(deg2rad(70.0));
        $this->cell('a', [], [
            ...self::quad(-20.0, 0.0, 0.0, -20.0, 20.0),
            [0, 0, -20, 0, 0, 20, 5, 5 * $slope, 20],
            [0, 0, -20, 5, 5 * $slope, 20, 5, 5 * $slope, -20],
        ]);

        $this->walk(60.0, self::WALK, 2.0);

        $this->assertLessThan(1.0, $this->feet(), 'a 70 degree slope is not climbed');
    }

    public function testSnapDownOnARampDownhill(): void
    {
        $this->scene(startX: 8.0, startY: 8.0 * tan(deg2rad(20.0)) + self::HALF);
        $slope = tan(deg2rad(20.0));
        $this->cell('a', [], [
            ...self::quad(-20.0, 0.0, 0.0, -20.0, 20.0),
            [0, 0, -20, 0, 0, 20, 20, 20 * $slope, 20],
            [0, 0, -20, 20, 20 * $slope, 20, 20, 20 * $slope, -20],
        ]);
        $this->tick(5);

        for ($i = 0; $i < 60; $i++) {
            $this->player->position = $this->player->position->add(new Vec3(-self::WALK / 60.0, 0.0, 0.0));
            $this->world->update(1.0 / 60.0);
            $this->assertTrue($this->controller->isGrounded, "frame {$i}: left the ramp going down");
        }
        $this->assertEqualsWithDelta(max(0.0, $this->player->position->x * $slope), $this->feet(), 0.05);
    }

    // ---- no tunnelling ---------------------------------------------------------------

    /** @return iterable<string, array{float}> */
    public static function slowFrames(): iterable
    {
        foreach ([1.0 / 30.0, 1.0 / 15.0, 1.0 / 8.0] as $dt) {
            yield sprintf('%.0f ms frames', $dt * 1000) => [$dt];
        }
    }

    #[DataProvider('slowFrames')]
    public function testAFastFallDoesNotTunnelThroughAThinGridBox(float $dt): void
    {
        $this->scene(startY: 60.0);
        $this->cell('a', [[1, -20.0, -0.05, -20.0, 20.0, 0.0, 20.0]]);

        $this->tick((int) (4.0 / $dt), $dt);

        $this->assertEqualsWithDelta(0.0, $this->feet(), 1e-6);
        $this->assertTrue($this->controller->isGrounded);
    }

    #[DataProvider('slowFrames')]
    public function testAFastFallDoesNotTunnelThroughAThinTriangleFloor(float $dt): void
    {
        $this->scene(startY: 60.0);
        $this->cell('a', [], self::quad(-20.0, 20.0, 0.0, -20.0, 20.0));

        $this->tick((int) (4.0 / $dt), $dt);

        $this->assertEqualsWithDelta(0.0, $this->feet(), 1e-6);
        $this->assertTrue($this->controller->isGrounded);
    }

    // ---- void guard --------------------------------------------------------------------

    public function testWithoutTheGuardACharacterOverAMissingCellFallsToThePlane(): void
    {
        $this->scene(planeY: 0.0, startY: 50.0);
        $this->cell('far', [[1, 100.0, -1.0, 100.0, 120.0, 0.0, 120.0]]);

        $this->tick(300);

        $this->assertEqualsWithDelta(0.0, $this->feet(), 1e-6, 'the plane caught it');
    }

    public function testTheVoidGuardHoldsACharacterWhoseCellHasNotArrivedAndReleasesItWhenItDoes(): void
    {
        $this->scene(planeY: 0.0, voidGuard: true, startY: 50.0 + self::HALF);
        $this->cell('far', [[1, 100.0, -1.0, 100.0, 120.0, 0.0, 120.0]]);

        $this->tick(120);

        $this->assertEqualsWithDelta(50.0, $this->feet(), 1e-6, 'held where it was, the plane does not count as support');
        $this->assertSame(120, $this->controller->voidTicks);
        $this->assertSame(0.0, $this->controller->velocity->y);

        // The cell under it arrives.
        $this->cell('under', [[2, -20.0, -1.0, -20.0, 20.0, 10.0, 20.0]]);
        $this->tick(120);

        $this->assertEqualsWithDelta(10.0, $this->feet(), 1e-6, 'fell onto the cell and stands there');
        $this->assertSame(0, $this->controller->voidTicks);
        $this->assertTrue($this->controller->isGrounded);
    }

    public function testTheVoidGuardHoldsWhenTheCellUnderTheCharacterIsEvicted(): void
    {
        $this->scene(planeY: -500.0, voidGuard: true);
        $this->cell('a', [[1, -20.0, -1.0, -20.0, 20.0, 0.0, 20.0]]);
        $this->tick(30);
        $this->assertSame(0, $this->controller->voidTicks);

        $this->grid->remove('a');
        $this->tick(30);

        $this->assertEqualsWithDelta(0.0, $this->feet(), 1e-6);
        $this->assertSame(30, $this->controller->voidTicks);
    }

    public function testTheVoidGuardNeverHoldsAJumpingCharacter(): void
    {
        $this->scene(planeY: -500.0, voidGuard: true);
        $this->cell('a', [[1, -20.0, -1.0, -20.0, 20.0, 0.0, 20.0]]);
        $this->tick(10);
        $this->grid->remove('a');
        $this->controller->velocity = new Vec3(0.0, 6.0, 0.0);
        $this->controller->isGrounded = false;

        $this->world->update(1.0 / 60.0);

        $this->assertGreaterThan(0.0, $this->feet(), 'rising');
        $this->assertSame(0, $this->controller->voidTicks);
    }

    public function testTheVoidGuardCountsAnEcsFloorAsSupport(): void
    {
        $this->scene(planeY: -500.0, voidGuard: true);
        // No grid content at all, but a mesh floor entity: the guard must not hold a character that stands on it.
        $floor = \PHPolygon\Physics\BVH::build([
            new \PHPolygon\Physics\Triangle(new Vec3(-20.0, 0.0, -20.0), new Vec3(-20.0, 0.0, 20.0), new Vec3(20.0, 0.0, 20.0)),
            new \PHPolygon\Physics\Triangle(new Vec3(-20.0, 0.0, -20.0), new Vec3(20.0, 0.0, 20.0), new Vec3(20.0, 0.0, -20.0)),
        ]);
        $transform = new Transform3D();
        $collider = new \PHPolygon\Component\MeshCollider3D(meshId: 'floor', isStatic: true);
        $collider->bvh = $floor;
        $collider->lastWorldMatrix = $transform->getWorldMatrix();
        $this->world->createEntity()->attach($transform)->attach($collider);

        $this->tick(60);

        $this->assertSame(0, $this->controller->voidTicks);
        $this->assertEqualsWithDelta(0.0, $this->feet(), 1e-6);
    }

    // ---- push-out ----------------------------------------------------------------------

    public function testATeleportIntoABuildingIsPushedOutToTheNearestFreeGround(): void
    {
        $this->scene(startX: 100.0);
        $this->cell('a', [
            [1, -50.0, -1.0, -50.0, 150.0, 0.0, 50.0],           // ground
            [2, 0.0, 0.0, -5.0, 10.0, 12.0, 5.0],                // a 10 x 12 x 10 m building
        ]);

        $this->controller->teleportTo($this->player, new Vec3(5.0, 6.0 + self::HALF, 0.0), 1);
        $this->tick(30);

        $x = $this->player->position->x;
        $z = $this->player->position->z;
        $outside = $x - self::RADIUS >= 10.0 - 1e-6 || $x + self::RADIUS <= 0.0 + 1e-6 || abs($z) - self::RADIUS >= 5.0 - 1e-6;
        $this->assertTrue($outside, "still inside the building at ({$x}, {$z})");
        $this->assertSame(1, $this->controller->pushedOut);
        $this->assertEqualsWithDelta(0.0, $this->feet(), 1e-6, 'standing on the ground beside it');
        $this->assertLessThanOrEqual(8.0, hypot($x - 5.0, $z), 'the nearest free spot, not a far one');
    }

    public function testThePushOutWaitsForColliderThatStreamInLate(): void
    {
        $this->scene(startX: 100.0);
        $this->cell('ground', [[1, -50.0, -1.0, -50.0, 150.0, 0.0, 50.0]]);

        $this->controller->teleportTo($this->player, new Vec3(5.0, 0.9, 0.0));
        $this->tick(20);
        $this->assertSame(0, $this->controller->pushedOut, 'nothing to push out of yet');

        $this->cell('building', [[2, 0.0, 0.0, -5.0, 10.0, 12.0, 5.0]]);
        $this->tick(30);

        // The building appeared around the character: it is pushed out before the box resolution can shove it into the floor.
        $x = $this->player->position->x;
        $z = $this->player->position->z;
        $this->assertTrue($x - self::RADIUS >= 10.0 - 1e-6 || $x + self::RADIUS <= 1e-6 || abs($z) - self::RADIUS >= 5.0 - 1e-6, "inside at ({$x}, {$z})");
        $this->assertEqualsWithDelta(0.0, $this->feet(), 1e-6);
        $this->assertSame(1, $this->controller->pushedOut);
    }

    public function testWalkingIntoAWallDuringThePushOutWindowIsNoTeleportTrap(): void
    {
        // A fresh teleport arms the check for 240 ticks. The walk adds its move to the transform before the tick, so a wall can put the
        // wanted position a few cm inside the box: that must not read as "trapped" and pop the character sideways.
        $this->scene(startX: 100.0);
        $this->cell('a', [[1, -50.0, -1.0, -50.0, 150.0, 0.0, 50.0], [2, 3.0, 0.0, -20.0, 4.0, 3.0, 20.0]]);
        $this->controller->teleportTo($this->player, new Vec3(-2.0, 0.9, 0.0));

        $this->walk(60.0, self::WALK, 2.0);

        $this->assertSame(0, $this->controller->pushedOut);
        $this->assertLessThanOrEqual(3.0 - self::RADIUS + 0.01, $this->player->position->x);
        $this->assertGreaterThan(3.0 - self::RADIUS - 0.2, $this->player->position->x, 'still at the wall, not thrown back');
        $this->assertEqualsWithDelta(0.0, abs($this->player->position->z), 1e-6, 'and not sideways');
    }

    public function testNothingIsPushedWhenTheCharacterIsFree(): void
    {
        $this->scene(startX: 100.0);
        $this->cell('a', [[1, -50.0, -1.0, -50.0, 150.0, 0.0, 50.0], [2, 0.0, 0.0, -5.0, 10.0, 12.0, 5.0]]);

        $this->controller->teleportTo($this->player, new Vec3(30.0, 0.9, 0.0));
        $this->tick(30);

        $this->assertSame(0, $this->controller->pushedOut);
        $this->assertEqualsWithDelta(30.0, $this->player->position->x, 1e-6);
    }

    public function testTheCheckStopsWhenItsTicksRunOut(): void
    {
        $this->scene(startX: 100.0);
        $this->cell('ground', [[1, -50.0, -1.0, -50.0, 150.0, 0.0, 50.0]]);
        $this->controller->teleportTo($this->player, new Vec3(30.0, 0.9, 0.0), 8);
        $this->tick(20);
        $this->assertSame(0, $this->controller->pushOutTicks);

        $this->cell('building', [[2, 0.0, 0.0, -5.0, 60.0, 12.0, 5.0]]);
        $this->tick(10);

        $this->assertSame(0, $this->controller->pushedOut, 'an unarmed character is not moved');
    }

    public function testStepOnABoxIsNotAnOverlap(): void
    {
        // A box the character could step onto does not trap it: placing the feet beside a 0.3 m curb is free.
        $this->scene(startX: 100.0);
        $this->cell('a', [[1, -50.0, -1.0, -50.0, 150.0, 0.0, 50.0], [2, 0.0, 0.0, -5.0, 10.0, 0.3, 5.0]]);

        $this->controller->teleportTo($this->player, new Vec3(5.0, 0.3 + self::HALF, 0.0));
        $this->tick(20);

        $this->assertSame(0, $this->controller->pushedOut);
    }

    // ---- the region cache and the source switch ------------------------------------------

    public function testAColliderThatStreamsInAfterTheRegionWasBuiltBlocksTheWalk(): void
    {
        $this->scene();
        $this->cell('ground', [[1, -50.0, -1.0, -50.0, 150.0, 0.0, 50.0]]);
        $this->tick(20);

        $this->cell('wall', [[2, 3.0, 0.0, -20.0, 4.0, 3.0, 20.0]]);
        $this->walk(60.0, self::WALK, 2.0);

        $this->assertLessThanOrEqual(3.0 - self::RADIUS + 0.01, $this->player->position->x);
    }

    public function testAColliderThatIsDeactivatedStopsBlocking(): void
    {
        $this->scene();
        $this->cell('ground', [[1, -50.0, -1.0, -50.0, 150.0, 0.0, 50.0]]);
        $this->cell('wall', [[2, 3.0, 0.0, -20.0, 4.0, 3.0, 20.0]]);
        $this->walk(60.0, self::WALK, 1.0);
        $this->assertLessThan(3.0, $this->player->position->x);

        $this->activate('ground');
        $this->walk(60.0, self::WALK, 1.0);

        $this->assertGreaterThan(4.0, $this->player->position->x);
    }

    public function testWalkingAcrossManyCellsKeepsStandingOnTheGround(): void
    {
        // 30 cells of 10 m along x, each its own region rebuild trigger: the region follows the walker.
        $this->scene(startX: 0.0);
        $names = [];
        for ($i = 0; $i < 30; $i++) {
            $names[] = "g{$i}";
            $this->cell("g{$i}", [[100 + $i, $i * 10.0, -1.0, -20.0, ($i + 1) * 10.0, 0.0, 20.0]]);
        }
        $this->activate(...$names);

        $trace = $this->walk(60.0, 12.0, 20.0);

        $this->assertGreaterThan(200.0, $this->player->position->x);
        $this->assertEqualsWithDelta(0.0, min($trace), 1e-6);
        $this->assertEqualsWithDelta(0.0, max($trace), 1e-6);
    }

    public function testWithoutASourceTheGridIsIgnoredAndNothingChanges(): void
    {
        $this->scene(startY: 3.0);
        $this->cell('a', [[1, -20.0, -1.0, -20.0, 20.0, 0.0, 20.0]]);
        $this->physics->setColliderSource(null);
        $this->assertNull($this->physics->colliderSource());

        $this->tick(120);

        $this->assertLessThan(-10.0, $this->feet(), 'falls through: no ECS collider, plane far below');
    }
}
