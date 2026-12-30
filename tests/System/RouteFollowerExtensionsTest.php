<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPolygon\Component\BoxCollider3D;
use PHPolygon\Component\NavMeshAgent;
use PHPolygon\Component\RouteFollower;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Event\EventDispatcher;
use PHPolygon\Event\RouteLapCompleted;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\System\RouteFollowerSystem;
use PHPolygon\Transport\RouteEnd;
use PHPUnit\Framework\TestCase;

/**
 * Agents and static colliders in the way, pitch on ramps, and a swapped route at the wrap of a lap.
 * Carrier: 1 m wide, 2 m long, margin 0.5 m, on a straight 20 m route along +X unless said otherwise.
 */
final class RouteFollowerExtensionsTest extends TestCase
{
    private const float DT = 1.0 / 60.0;

    private World $world;
    private EventDispatcher $events;

    protected function setUp(): void
    {
        $this->world = new World();
        $this->events = new EventDispatcher();
        $this->world->addSystem(new RouteFollowerSystem($this->events));
    }

    /** @param list<Vec3>|null $points */
    private function carrier(?array $points = null, float $speed = 2.0, RouteEnd $end = RouteEnd::Once, ?World $world = null): RouteFollower
    {
        $entity = ($world ?? $this->world)->createEntity();
        $follower = new RouteFollower(
            $points ?? [new Vec3(0.0, 0.0, 0.0), new Vec3(20.0, 0.0, 0.0)],
            $speed,
            $end,
            width: 1.0,
            length: 2.0,
        );
        $entity->attach(new Transform3D());
        $entity->attach($follower);

        return $follower;
    }

    private function elapse(float $seconds, ?World $world = null): void
    {
        for ($i = (int) round($seconds / self::DT); $i > 0; $i--) {
            ($world ?? $this->world)->update(self::DT);
        }
    }

    private function position(int $id = 1, ?World $world = null): Vec3
    {
        return ($world ?? $this->world)->getComponent($id, Transform3D::class)->position;
    }

    private function forward(int $id = 1): Vec3
    {
        return $this->world->getComponent($id, Transform3D::class)->rotation->rotateVec3(new Vec3(0.0, 0.0, 1.0));
    }

    private function agentAt(float $x, float $z): int
    {
        $entity = $this->world->createEntity();
        $entity->attach(new Transform3D(new Vec3($x, 0.0, $z)));
        $entity->attach(new NavMeshAgent());

        return $entity->id;
    }

    private function wall(float $x, Vec3 $size, float $y = 1.0, ?Quaternion $rotation = null, bool $trigger = false): int
    {
        $entity = $this->world->createEntity();
        $entity->attach(new Transform3D(new Vec3($x, $y, 0.0), $rotation));
        $entity->attach(new BoxCollider3D($size, isTrigger: $trigger));

        return $entity->id;
    }

    public function testAnAgentIsDrivenThroughUnlessTheFollowerAsksToWaitForIt(): void
    {
        $follower = $this->carrier();
        $this->agentAt(10.0, 0.0);
        $this->elapse(12.0);

        self::assertEqualsWithDelta(20.0, $this->position()->x, 1e-6);
        self::assertFalse($follower->isBlocked());
    }

    public function testAnAgentStopsAFollowerThatAsksForIt(): void
    {
        $follower = $this->carrier();
        $follower->avoidAgents = true;
        $agent = $this->agentAt(10.0, 0.0);
        $this->elapse(12.0);

        // Front edge (centre + 1 m) plus the 0.5 m margin stays clear of the agent's 0.5 m circle.
        self::assertLessThan(10.0 - 0.5 - 1.0 - 0.5 + 1e-6, $this->position()->x);
        self::assertGreaterThan(7.5, $this->position()->x);
        self::assertTrue($follower->isBlocked());
        self::assertSame($agent, $follower->blockedBy);
    }

    public function testAFollowerGoesOnWhenTheAgentWalksAway(): void
    {
        $follower = $this->carrier();
        $follower->avoidAgents = true;
        $agent = $this->agentAt(10.0, 0.0);
        $this->elapse(8.0);
        self::assertTrue($follower->isBlocked());

        $this->world->getComponent($agent, Transform3D::class)->position = new Vec3(10.0, 0.0, 5.0);
        $this->elapse(8.0);

        self::assertFalse($follower->isBlocked());
        self::assertEqualsWithDelta(20.0, $this->position()->x, 1e-6);
    }

    public function testAStaticWallIsDrivenThroughUnlessAsked(): void
    {
        $follower = $this->carrier();
        $this->wall(10.0, new Vec3(0.4, 2.0, 4.0));
        $this->elapse(12.0);

        self::assertEqualsWithDelta(20.0, $this->position()->x, 1e-6);
        self::assertFalse($follower->isBlocked());
    }

    public function testAStaticWallStopsAFollowerThatAsksForIt(): void
    {
        $follower = $this->carrier();
        $follower->avoidStatic = true;
        $wall = $this->wall(10.0, new Vec3(0.4, 2.0, 4.0));
        $this->elapse(12.0);

        // The wall's near face is at 9.8; the front edge plus margin stay clear of it.
        self::assertLessThan(9.8 - 0.5 - 1.0 + 1e-6, $this->position()->x);
        self::assertGreaterThan(8.0, $this->position()->x);
        self::assertSame($wall, $follower->blockedBy);
    }

    public function testAWallThatAppearsLaterIsSeenWithinTheRefreshInterval(): void
    {
        $follower = $this->carrier();
        $follower->avoidStatic = true;
        $this->elapse(1.0);
        self::assertEqualsWithDelta(2.0, $this->position()->x, 1e-3);

        $wall = $this->wall(10.0, new Vec3(0.4, 2.0, 4.0));
        $this->elapse(8.5);

        self::assertLessThan(8.31, $this->position()->x);
        self::assertSame($wall, $follower->blockedBy);
    }

    public function testManyWallsFarAwayDoNotMatterAndTheNearOneDoes(): void
    {
        $follower = $this->carrier();
        $follower->avoidStatic = true;
        for ($i = 0; $i < 200; $i++) {
            $far = $this->world->createEntity();
            $far->attach(new Transform3D(new Vec3(-300.0 + $i * 3.0, 1.0, 100.0 + $i)));
            $far->attach(new BoxCollider3D(new Vec3(1.0, 2.0, 1.0)));
        }
        $near = $this->wall(15.0, new Vec3(0.4, 2.0, 4.0));
        $this->elapse(12.0);

        self::assertSame($near, $follower->blockedBy);
        self::assertGreaterThan(12.0, $this->position()->x);
        self::assertLessThan(13.31, $this->position()->x);
    }

    public function testAWallTurnedAboutTheVerticalAxisCountsAsThatBox(): void
    {
        $follower = $this->carrier();
        $follower->avoidStatic = true;
        // 4 m along X turned a quarter: 0.4 m along X, 4 m across the route.
        $this->wall(10.0, new Vec3(4.0, 2.0, 0.4), rotation: Quaternion::fromEuler(0.0, M_PI / 2.0, 0.0));
        $this->elapse(12.0);

        self::assertLessThan(9.8 - 0.5 - 1.0 + 1e-6, $this->position()->x);
        self::assertGreaterThan(8.0, $this->position()->x);
    }

    public function testAFloorTriggersAndWallsBesideTheRouteAreNotInTheWay(): void
    {
        $follower = $this->carrier();
        $follower->avoidStatic = true;
        // A floor slab whose top is at the route's height.
        $this->wall(10.0, new Vec3(30.0, 0.2, 30.0), y: -0.1);
        // A trigger volume across the route, and a wall 3 m to the side.
        $this->wall(12.0, new Vec3(0.4, 2.0, 4.0), trigger: true);
        $side = $this->world->createEntity();
        $side->attach(new Transform3D(new Vec3(15.0, 1.0, 3.0)));
        $side->attach(new BoxCollider3D(new Vec3(6.0, 2.0, 0.4)));
        $this->elapse(12.0);

        self::assertEqualsWithDelta(20.0, $this->position()->x, 1e-6);
        self::assertFalse($follower->isBlocked());
    }

    public function testTheCarriersOwnColliderAndItsChildrenAreNotInItsWay(): void
    {
        $follower = $this->carrier();
        $follower->avoidStatic = true;
        $this->world->attachComponent(1, new BoxCollider3D(new Vec3(1.0, 1.0, 2.0)));
        $child = $this->world->createEntity();
        $child->attach(new Transform3D(new Vec3(0.0, 0.5, 0.0), parentEntityId: 1));
        $child->attach(new BoxCollider3D(new Vec3(0.5, 0.5, 0.5)));
        $this->world->getComponent(1, Transform3D::class)->childEntityIds[] = $child->id;
        $this->elapse(12.0);

        self::assertEqualsWithDelta(20.0, $this->position()->x, 1e-6);
    }

    public function testAFollowerStaysLevelByDefaultAndPitchesOnARampWhenAsked(): void
    {
        $ramp = [new Vec3(0.0, 0.0, 0.0), new Vec3(10.0, 0.0, 0.0), new Vec3(20.0, 2.0, 0.0)];
        $level = $this->carrier($ramp);
        $this->elapse(7.5);
        self::assertEqualsWithDelta(0.0, $this->forward()->y, 1e-9);

        $world = new World();
        $world->addSystem(new RouteFollowerSystem());
        $tilted = $this->carrier($ramp, world: $world);
        $tilted->followSlope = true;
        $this->elapse(7.5, $world);
        $forward = $world->getComponent(1, Transform3D::class)->rotation->rotateVec3(new Vec3(0.0, 0.0, 1.0));
        $angle = atan2(2.0, 10.0);
        self::assertEqualsWithDelta(sin($angle), $forward->y, 1e-3, 'nose up on the way up');
        self::assertEqualsWithDelta(cos($angle), $forward->x, 1e-3);
        self::assertEqualsWithDelta(0.0, $forward->z, 1e-9);
    }

    public function testThePitchBuildsUpAsTheFrontReachesTheSlopeAndLevelsOutAtTheTop(): void
    {
        $follower = $this->carrier([new Vec3(0.0, 0.0, 0.0), new Vec3(10.0, 0.0, 0.0), new Vec3(20.0, 2.0, 0.0), new Vec3(30.0, 2.0, 0.0)]);
        $follower->followSlope = true;
        $pitch = [];
        foreach ([4.4, 5.0, 5.4, 7.6, 10.0, 12.0] as $at) {
            $this->world->getComponent(1, RouteFollower::class)->restart();
            $this->world->getComponent(1, RouteFollower::class)->clock = $at;
            $this->world->update(self::DT);
            $pitch[sprintf('%.1f', $at)] = $this->forward()->y;
        }

        self::assertEqualsWithDelta(0.0, $pitch['4.4'], 1e-9, 'both ends still on the flat');
        self::assertGreaterThan(0.0, $pitch['5.0']);
        self::assertGreaterThan($pitch['5.0'], $pitch['5.4'], 'the tilt builds up as the front climbs');
        self::assertGreaterThan($pitch['5.4'], $pitch['7.6'], 'full tilt with both ends on the ramp');
        self::assertLessThan($pitch['7.6'], $pitch['10.0'], 'the front is over the top again');
        self::assertGreaterThan(0.0, $pitch['10.0']);
        self::assertEqualsWithDelta(0.0, $pitch['12.0'], 1e-9, 'level at the top');
    }

    public function testTheWayBackDownTiltsTheNoseDownOrKeepsItUpWhenReversing(): void
    {
        $ramp = [new Vec3(0.0, 0.0, 0.0), new Vec3(10.0, 0.0, 0.0), new Vec3(20.0, 2.0, 0.0)];
        $angle = atan2(2.0, 10.0);
        foreach ([false => -1.0, true => 1.0] as $reverse => $sign) {
            $world = new World();
            $world->addSystem(new RouteFollowerSystem());
            $follower = $this->carrier($ramp, 4.0, RouteEnd::PingPong, $world);
            $follower->followSlope = true;
            $follower->reverseOnReturn = (bool) $reverse;
            // Out is 20.1 m at 4 m/s; 6 s in the clock is well into the return leg, back on the ramp.
            $follower->clock = 5.0 + 1.5;
            $world->update(self::DT);
            $forward = $world->getComponent(1, Transform3D::class)->rotation->rotateVec3(new Vec3(0.0, 0.0, 1.0));
            self::assertEqualsWithDelta($sign * sin($angle), $forward->y, 1e-2, $reverse ? 'reversing keeps the nose up' : 'turned round: nose down');
        }
    }

    public function testAVehicleWhoseFrontIsNotItsLocalZStillPitchesNoseUp(): void
    {
        $follower = $this->carrier([new Vec3(0.0, 0.0, 0.0), new Vec3(10.0, 0.0, 0.0), new Vec3(20.0, 2.0, 0.0)]);
        $follower->followSlope = true;
        // Built with its front along local +X: turned a quarter back from the route heading.
        $follower->yawOffset = -M_PI / 2.0;
        $this->elapse(7.5);

        $rotation = $this->world->getComponent(1, Transform3D::class)->rotation;
        $nose = $rotation->rotateVec3(new Vec3(1.0, 0.0, 0.0));
        $side = $rotation->rotateVec3(new Vec3(0.0, 0.0, 1.0));
        self::assertEqualsWithDelta(sin(atan2(2.0, 10.0)), $nose->y, 1e-3, 'nose up, not rolled');
        self::assertEqualsWithDelta(0.0, $side->y, 1e-9);
    }

    public function testWheelContactsNeverSinkIntoABumpAndRestOnIt(): void
    {
        // A 0.3 m high, 1 m long bump with 1 m ramps on a flat route.
        $points = [new Vec3(0.0, 0.0, 0.0), new Vec3(10.0, 0.0, 0.0), new Vec3(11.0, 0.3, 0.0), new Vec3(12.0, 0.3, 0.0), new Vec3(13.0, 0.0, 0.0), new Vec3(30.0, 0.0, 0.0)];
        $height = static function (float $x): float {
            return match (true) {
                $x <= 10.0 || $x >= 13.0 => 0.0,
                $x < 11.0 => 0.3 * ($x - 10.0),
                $x > 12.0 => 0.3 * (13.0 - $x),
                default => 0.3,
            };
        };
        $contacts = [2.0, -1.0, -2.0];
        foreach ([false, true] as $backwardsBuilt) {
            $world = new World();
            $world->addSystem(new RouteFollowerSystem());
            $follower = $this->carrier($points, 2.0, world: $world);
            $follower->wheelContacts = $contacts;
            $follower->yawOffset = $backwardsBuilt ? -M_PI / 2.0 : 0.0;
            $local = $backwardsBuilt ? new Vec3(1.0, 0.0, 0.0) : new Vec3(0.0, 0.0, 1.0);
            $touched = 0;
            for ($tick = 0; $tick < 900; $tick++) {
                $world->update(self::DT);
                $transform = $world->getComponent(1, Transform3D::class);
                $gap = INF;
                foreach ($contacts as $offset) {
                    $wheel = $transform->position->add($transform->rotation->rotateVec3($local->mul($offset)));
                    $gap = min($gap, $wheel->y - $height($wheel->x));
                }
                self::assertGreaterThan(-0.015, $gap, "a wheel sinks in at x {$transform->position->x}");
                $touched += $gap < 0.015 ? 1 : 0;
            }
            self::assertGreaterThan(890, $touched, 'some wheel is always on the ground');
        }
    }

    public function testAQueuedRouteTakesOverAtTheWrapAndNotBefore(): void
    {
        $square = [new Vec3(0.0, 0.0, 0.0), new Vec3(10.0, 0.0, 0.0), new Vec3(10.0, 0.0, 10.0), new Vec3(0.0, 0.0, 10.0), new Vec3(0.0, 0.0, 0.0)];
        $follower = $this->carrier($square, 4.0, RouteEnd::Loop);
        $follower->addStop(0.0, 2.0);
        // The same square with a second stop of 1 s at half way: a lap of 1 + 5 + 1 + 5 seconds.
        $follower->queueRoute($square, [[0.0, 1.0], [20.0, 1.0]]);
        $laps = [];
        $this->events->listen(RouteLapCompleted::class, static function (RouteLapCompleted $e) use (&$laps): void {
            $laps[] = [$e->laps, $e->routeChanged];
        });

        // The old lap: 2 s dwell + 40 m at 4 m/s = 12 s.
        $this->elapse(11.9);
        self::assertSame([], $laps);
        self::assertCount(2, $follower->stops, 'still the old stops');
        self::assertTrue($follower->routeQueued);

        $this->elapse(0.3);
        self::assertSame([[1, true]], $laps);
        self::assertCount(4, $follower->stops);
        self::assertFalse($follower->routeQueued);
        self::assertSame(1, $follower->laps);
        self::assertEqualsWithDelta(12.0, $follower->timetable()->period(), 1e-9);
        self::assertLessThan(0.5, $follower->clock, 'the new route starts again at its own zero');

        $this->elapse(12.0);
        self::assertSame([[1, true], [2, false]], $laps, 'the next wrap is just a lap');
    }

    public function testLapsAreCountedWithoutAQueuedRouteAndNotForARouteDrivenOnce(): void
    {
        $this->carrier([new Vec3(0.0, 0.0, 0.0), new Vec3(10.0, 0.0, 0.0), new Vec3(0.0, 0.0, 0.0)], 5.0, RouteEnd::Loop);
        $once = $this->carrier([new Vec3(0.0, 0.0, 50.0), new Vec3(20.0, 0.0, 50.0)]);
        $this->elapse(9.0);

        // 20 m round at 5 m/s: 4 s a lap.
        self::assertSame(2, $this->world->getComponent(1, RouteFollower::class)->laps);
        self::assertSame(0, $once->laps);
    }

    public function testASwappedRouteIsDeterministicAnyWayTheTicksAreCut(): void
    {
        $square = [new Vec3(0.0, 0.0, 0.0), new Vec3(10.0, 0.0, 0.0), new Vec3(10.0, 0.0, 10.0), new Vec3(0.0, 0.0, 10.0), new Vec3(0.0, 0.0, 0.0)];
        $run = function (float $dt) use ($square): array {
            $world = new World();
            $world->addSystem(new RouteFollowerSystem());
            $follower = $this->carrier($square, 4.0, RouteEnd::Loop, $world);
            $follower->addStop(0.0, 2.0);
            $follower->queueRoute(array_slice($square, 0, 4) + [4 => $square[0]], [[0.0, 1.0], [20.0, 1.0]]);
            for ($t = 0.0; $t < 30.0 - 1e-9; $t += $dt) {
                $world->update($dt);
            }
            $p = $world->getComponent(1, Transform3D::class)->position;

            return [$follower->laps, round($p->x, 6), round($p->z, 6)];
        };

        self::assertSame($run(1.0 / 60.0), $run(1.0 / 60.0));
        $coarse = $run(1.0 / 30.0);
        $fine = $run(1.0 / 60.0);
        self::assertSame($fine[0], $coarse[0]);
        self::assertEqualsWithDelta($fine[1], $coarse[1], 0.2);
        self::assertEqualsWithDelta($fine[2], $coarse[2], 0.2);
    }
}
