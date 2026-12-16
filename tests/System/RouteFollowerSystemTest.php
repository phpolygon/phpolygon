<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPUnit\Framework\TestCase;
use PHPolygon\Component\BoxCollider3D;
use PHPolygon\Component\CharacterController3D;
use PHPolygon\Component\GateActivator;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\RollerShutter;
use PHPolygon\Component\RollerShutterState;
use PHPolygon\Component\RouteFollower;
use PHPolygon\Component\RouteObstacle;
use PHPolygon\Component\SignalSpin;
use PHPolygon\Component\Signals;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\Serializer\AttributeSerializer;
use PHPolygon\ECS\World;
use PHPolygon\Event\EventDispatcher;
use PHPolygon\Event\RouteBlocked;
use PHPolygon\Event\RouteCleared;
use PHPolygon\Event\RouteStopLeft;
use PHPolygon\Event\RouteStopReached;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\Prefab\Door\DoorBuilder;
use PHPolygon\Prefab\Door\DoorMaterials;
use PHPolygon\Scene\SceneBuilder;
use PHPolygon\System\Physics3DSystem;
use PHPolygon\System\RollerShutterSystem;
use PHPolygon\System\RouteFollowerSystem;
use PHPolygon\System\SignalMotionSystem;
use PHPolygon\Transport\RouteEnd;

/** A carrier 1 m wide and 2 m long, margin 0.5 m, on a straight 20 m route along +X unless said otherwise. */
final class RouteFollowerSystemTest extends TestCase
{
    private const float DT = 1.0 / 60.0;
    private const float LENGTH = 2.0;
    private const float MARGIN = 0.5;

    private World $world;
    private RouteFollowerSystem $system;
    private EventDispatcher $events;

    protected function setUp(): void
    {
        $this->world = new World();
        $this->events = new EventDispatcher();
        $this->system = new RouteFollowerSystem($this->events);
        $this->world->addSystem($this->system);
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
            length: self::LENGTH,
        );
        $entity->attach(new Transform3D());
        $entity->attach(new MeshRenderer('box', 'mat'));
        $entity->attach($follower);

        return $follower;
    }

    private function person(float $x, float $z, ?World $world = null): int
    {
        $entity = ($world ?? $this->world)->createEntity();
        $entity->attach(new Transform3D(new Vec3($x, 0.9, $z)));
        $entity->attach(new CharacterController3D(height: 1.8, radius: 0.4));

        return $entity->id;
    }

    private function position(int $id = 1, ?World $world = null): Vec3
    {
        return ($world ?? $this->world)->getComponent($id, Transform3D::class)->position;
    }

    private function elapse(float $seconds, ?World $world = null): void
    {
        for ($i = (int) round($seconds / self::DT); $i > 0; $i--) {
            ($world ?? $this->world)->update(self::DT);
        }
    }

    private function id(RouteFollower $follower): int
    {
        foreach ($this->world->componentPool(RouteFollower::class) as $id => $other) {
            if ($other === $follower) {
                return $id;
            }
        }
        self::fail('unknown follower');
    }

    public function testDrivesAlongABentRouteAndFacesTheWayItGoes(): void
    {
        $this->carrier([new Vec3(0.0, 0.0, 0.0), new Vec3(4.0, 0.0, 0.0), new Vec3(4.0, 0.0, 4.0)]);
        $id = 1;

        $this->elapse(1.0);
        self::assertEqualsWithDelta(2.0, $this->position($id)->x, 1e-6);
        $forward = $this->world->getComponent($id, Transform3D::class)->rotation->rotateVec3(new Vec3(0.0, 0.0, 1.0));
        self::assertEqualsWithDelta(1.0, $forward->x, 1e-6);

        $this->elapse(2.0);
        self::assertEqualsWithDelta(4.0, $this->position($id)->x, 1e-6);
        self::assertEqualsWithDelta(2.0, $this->position($id)->z, 1e-6);
        $forward = $this->world->getComponent($id, Transform3D::class)->rotation->rotateVec3(new Vec3(0.0, 0.0, 1.0));
        self::assertEqualsWithDelta(1.0, $forward->z, 1e-6);
    }

    public function testDwellsAtItsStopAndSaysSo(): void
    {
        $follower = $this->carrier();
        $follower->addStop(4.0, 3.0);
        $reached = [];
        $this->events->listen(RouteStopReached::class, static function (RouteStopReached $e) use (&$reached): void {
            $reached[] = $e->stopIndex;
        });

        $this->elapse(3.5);
        self::assertEqualsWithDelta(4.0, $this->position()->x, 1e-6);
        self::assertSame([0], $reached);
        $this->elapse(2.5);
        self::assertEqualsWithDelta(6.0, $this->position()->x, 0.05);
    }

    public function testAShipStaysAtItsBerthUntilLetGoAndSaysWhenItLeaves(): void
    {
        $follower = $this->carrier();
        $follower->addStop(4.0, 3.0);
        $follower->runChannel = 'sail';
        $signals = new Signals(['sail' => true]);
        $this->world->entity(1)->attach($signals);
        $log = [];
        $this->events->listen(RouteStopReached::class, static function (RouteStopReached $e) use (&$log, $signals): void {
            $log[] = 'reached';
            $signals->set('sail', false); // moored: loading takes as long as it takes
        });
        $this->events->listen(RouteStopLeft::class, static function (RouteStopLeft $e) use (&$log): void {
            $log[] = "left {$e->stopIndex}";
        });

        $this->elapse(20.0);
        self::assertSame(['reached'], $log);
        self::assertEqualsWithDelta(4.0, $this->position()->x, 1e-6);
        $signals->set('sail', true);
        $this->elapse(5.0);
        self::assertSame(['reached', 'left 0'], $log);
        self::assertGreaterThan(4.5, $this->position()->x);
    }

    public function testAPersonInTheWayStopsItAndItNeverReachesThem(): void
    {
        $floor = $this->world->createEntity();
        $floor->attach(new Transform3D(new Vec3(10.0, -0.5, 0.0)));
        $floor->attach(new BoxCollider3D(new Vec3(40.0, 1.0, 10.0)));
        $this->world->addSystem(new Physics3DSystem());
        $follower = $this->carrier();
        $id = 2;
        // A solid carrier: had it moved into the person, physics would have pushed them out.
        $this->world->entity($id)->attach(new BoxCollider3D(new Vec3(1.0, 1.5, self::LENGTH), new Vec3(0.0, 0.75, 0.0)));
        $person = $this->person(8.0, 0.2);
        $blocked = [];
        $cleared = 0;
        $this->events->listen(RouteBlocked::class, static function (RouteBlocked $e) use (&$blocked): void {
            $blocked[] = $e->obstacleId;
        });
        $this->events->listen(RouteCleared::class, static function () use (&$cleared): void {
            $cleared++;
        });

        for ($i = 0; $i < 900; $i++) {
            $this->world->update(self::DT);
            $gap = (8.0 - 0.4) - ($this->position($id)->x + self::LENGTH / 2.0);
            self::assertGreaterThanOrEqual(self::MARGIN - 1e-6, $gap, "tick $i");
        }
        self::assertEqualsWithDelta(8.0, $this->position($person)->x, 1e-9, 'nobody was pushed');
        self::assertEqualsWithDelta(0.2, $this->position($person)->z, 1e-9);
        self::assertTrue($follower->isBlocked());
        self::assertSame([$person], $blocked);
        // It stops short by the sweep resolution at most.
        self::assertLessThan(self::MARGIN + 0.15, (8.0 - 0.4) - ($this->position($id)->x + self::LENGTH / 2.0));

        $this->world->destroyEntity($person);
        $this->elapse(12.0);
        self::assertFalse($follower->isBlocked());
        self::assertSame(1, $cleared);
        self::assertEqualsWithDelta(20.0, $this->position($id)->x, 1e-6);
    }

    public function testSomeoneSteppingInRightInFrontStopsItAtOnce(): void
    {
        $this->carrier();
        $this->elapse(2.0);
        $x = $this->position()->x;
        $this->person($x + 1.6, 0.0);

        $this->elapse(3.0);
        self::assertSame($x, $this->position()->x);
    }

    public function testAPersonBesideOrBehindDoesNotStopIt(): void
    {
        $this->carrier();
        $this->person(8.0, 1.2);       // clear of width / 2 + side margin + radius
        $this->person(-1.5, 0.0);      // behind the start

        $this->elapse(11.0);
        self::assertEqualsWithDelta(20.0, $this->position()->x, 1e-6);
    }

    public function testAPersonTouchingItsSideAheadStopsIt(): void
    {
        $this->carrier();
        $this->person(8.0, 1.0);

        $this->elapse(11.0);
        self::assertLessThan(8.0, $this->position()->x);
    }

    public function testTheSweepFollowsTheRouteRoundACorner(): void
    {
        $route = [new Vec3(0.0, 0.0, 0.0), new Vec3(4.0, 0.0, 0.0), new Vec3(4.0, 0.0, 10.0)];
        $follower = $this->carrier($route);
        $this->person(4.0, 5.0);       // round the corner
        $this->person(8.0, 0.0);       // straight ahead of the first leg, but off the route

        $this->elapse(12.0);
        self::assertEqualsWithDelta(4.0, $this->position()->x, 1e-6);
        $gap = (5.0 - 0.4) - ($this->position()->z + self::LENGTH / 2.0);
        self::assertGreaterThanOrEqual(self::MARGIN - 1e-6, $gap);
        self::assertLessThan(self::MARGIN + 0.15, $gap);
        self::assertTrue($follower->isBlocked());
    }

    public function testFollowersQueueBehindEachOtherAndObstaclesAndFilters(): void
    {
        $system = new RouteFollowerSystem(blocksFor: static fn (int $body, int $follower, World $world): bool => !$world->hasComponent($body, CharacterController3D::class));
        $this->world = new World();
        $this->world->addSystem($system);
        $this->carrier();
        $this->carrier();
        $first = $this->world->getComponent(1, RouteFollower::class);
        $first->clock = 4.0;           // 8 m ahead of the second
        $barrier = $this->world->createEntity();
        $barrier->attach(new Transform3D(new Vec3(16.0, 0.0, 0.0)));
        $barrier->attach(new RouteObstacle(width: 0.5, height: 1.0, depth: 3.0));
        $this->person(5.0, 0.0);       // filtered out by the game

        $this->elapse(15.0);
        $front = $this->position(1)->x;
        self::assertGreaterThanOrEqual(self::MARGIN - 1e-6, (16.0 - 0.25) - ($front + 1.0));
        self::assertGreaterThan(12.0, $front);
        $gap = ($front - 1.0) - ($this->position(2)->x + 1.0);
        self::assertGreaterThanOrEqual(self::MARGIN - 1e-6, $gap);
        self::assertLessThan(self::MARGIN + 0.15, $gap);
    }

    public function testTheClockOnlyRunsWhileItsChannelIsOn(): void
    {
        $follower = $this->carrier();
        $follower->runChannel = 'go';
        $this->world->entity(1)->attach($signals = new Signals());

        $this->elapse(2.0);
        self::assertSame(0.0, $follower->clock);
        $signals->set('go', true);
        $this->elapse(1.0);
        self::assertEqualsWithDelta(2.0, $this->position()->x, 1e-6);
    }

    public function testItHoldsAShutterOpenWaitsForItAndReleasesItBehind(): void
    {
        $this->world = new World();
        $this->world->addSystem(new RouteFollowerSystem());
        $this->world->addSystem(new RollerShutterSystem());

        $builder = DoorBuilder::rollerShutter(4.0, 3.0, openSpeed: 0.2)->withPrefix('Gate')
            ->configure(static function (RollerShutter $s): void {
                $s->proximity = false;         // only the follower's hold opens it
                $s->closeDelay = 0.0;
            });
        $scene = new SceneBuilder();
        $builder->build(
            $scene,
            new Vec3(8.0, 1.5, 0.0),
            Quaternion::fromAxisAngle(new Vec3(0.0, 1.0, 0.0), M_PI / 2.0),
            new DoorMaterials(panel: 'slats', frame: 'casing'),
        );
        $gateId = $scene->materialize($this->world)['Gate_Shutter'];
        $gate = $this->world->getComponent($gateId, RollerShutter::class);
        $this->carrier();
        $id = $this->id($this->world->getComponent(array_key_last($this->world->componentPool(RouteFollower::class)), RouteFollower::class));
        $this->world->entity($id)->attach(new GateActivator(width: 1.0, height: 1.5, depth: self::LENGTH));

        $held = false;
        $waited = false;
        for ($i = 0; $i < 1800; $i++) {
            $this->world->update(self::DT);
            $x = $this->position($id)->x;
            $held = $held || $gate->isHeld();
            // Under the curtain only while it is higher than the carrier.
            if ($x + 1.0 > 8.0 - 0.03 && $x - 1.0 < 8.0 + 0.03) {
                self::assertGreaterThanOrEqual(1.5, $gate->lift, "tick $i");
            }
            $waited = $waited || $this->world->getComponent($id, RouteFollower::class)->isBlocked();
        }
        self::assertTrue($held);
        self::assertTrue($waited, 'the curtain was still down when it got there');
        self::assertEqualsWithDelta(20.0, $this->position($id)->x, 1e-6);
        self::assertFalse($gate->isHeld());
        self::assertSame(RollerShutterState::Closed, $gate->state);
    }

    public function testALockedShutterKeepsItWaitingInFrontOfTheCurtain(): void
    {
        $this->world->addSystem(new RollerShutterSystem());
        $scene = new SceneBuilder();
        DoorBuilder::rollerShutter(4.0, 3.0)->withPrefix('Gate')
            ->configure(static fn (RollerShutter $s) => $s->lock())
            ->build(
                $scene,
                new Vec3(8.0, 1.5, 0.0),
                Quaternion::fromAxisAngle(new Vec3(0.0, 1.0, 0.0), M_PI / 2.0),
                new DoorMaterials(panel: 'slats', frame: 'casing'),
            );
        $scene->materialize($this->world);
        $this->carrier();
        $id = array_key_last($this->world->componentPool(RouteFollower::class));

        $this->elapse(12.0);
        $front = $this->position($id)->x + 1.0;
        self::assertLessThanOrEqual(8.0 - 0.03 - self::MARGIN + 1e-6, $front);
        self::assertGreaterThan(8.0 - 0.03 - self::MARGIN - 0.15, $front);
    }

    public function testWheelsTurnWithTheDistanceDriven(): void
    {
        $this->world->addSystem(new SignalMotionSystem());
        $this->carrier();
        $wheel = $this->world->createEntity();
        $wheel->attach($transform = new Transform3D(parentEntityId: 1));
        $wheel->attach($spin = new SignalSpin(new Vec3(1.0, 0.0, 0.0), radius: 0.3));
        $spin->followRoute = true;
        $this->world->getComponent(1, Transform3D::class)->childEntityIds[] = $wheel->id;

        $this->elapse(1.5);
        $distance = $this->position()->x;
        self::assertEqualsWithDelta(3.0, $distance, 1e-6);
        self::assertEqualsWithDelta(fmod($distance / 0.3, 2.0 * M_PI), $spin->angle, 1e-9);
        self::assertTrue($transform->rotation->equals(Quaternion::fromAxisAngle(new Vec3(1.0, 0.0, 0.0), $spin->angle)));
    }

    /** A scene with a stop, a ping-pong route and a person who steps aside later. */
    private function scene(World $world): int
    {
        $world->addSystem(new RouteFollowerSystem());
        $follower = $this->carrier(
            [new Vec3(0.0, 0.0, 0.0), new Vec3(6.0, 0.0, 0.0), new Vec3(6.0, 0.0, 6.0)],
            speed: 1.7,
            end: RouteEnd::PingPong,
            world: $world,
        );
        $follower->acceleration = 0.9;
        $follower->addStop(3.0, 0.7);

        return $this->person(6.0, 3.0, $world);
    }

    public function testTheSameStepsGiveTheSamePlacesAlsoAcrossASaveAndALoad(): void
    {
        $whole = new World();
        $person = $this->scene($whole);
        $copy = new World();
        $this->scene($copy);

        $leave = static function (World $world, int $tick) use ($person): void {
            if ($tick === 900) {
                $world->destroyEntity($person);
            }
        };
        // Saved while it drives, while it stands in front of the person and in the middle of getting going again.
        $loaded = null;
        $serializer = new AttributeSerializer();
        for ($i = 0; $i < 1500; $i++) {
            $leave($whole, $i);
            $whole->update(self::DT);
            $leave($copy, $i);
            $copy->update(self::DT);
            self::assertSame($this->position(1, $whole)->toArray(), $this->position(1, $copy)->toArray(), "tick $i");

            if ($loaded !== null) {
                $leave($loaded, $i);
                $loaded->update(self::DT);
                self::assertSame($this->position(1, $whole)->toArray(), $this->position(1, $loaded)->toArray(), "loaded, tick $i");
            }
            $follower = $whole->getComponent(1, RouteFollower::class);
            if ($i === 800) {
                self::assertTrue($follower->isBlocked());
                self::assertSame(0.0, $follower->drive);
            }
            if ($i === 920) {
                self::assertGreaterThan(0.0, $follower->drive);
                self::assertLessThan(1.0, $follower->drive);
            }
            if ($i === 100 || $i === 800 || $i === 920) {
                $json = json_encode($serializer->toArray($whole->getComponent(1, RouteFollower::class)), JSON_THROW_ON_ERROR);
                $loaded = new World();
                $this->scene($loaded);
                $loaded->detachComponent(1, RouteFollower::class);
                $loaded->attachComponent(1, $serializer->fromArray(json_decode($json, true, 16, JSON_THROW_ON_ERROR), RouteFollower::class));
                if ($i >= 900) {
                    $loaded->destroyEntity($person);
                }
            }
        }
        self::assertLessThan(6.0, $this->position(1, $whole)->z);
    }

    public function testAFarFollowerIsSimulatedTheSameButNotDrawn(): void
    {
        $near = new World();
        $near->addSystem(new RouteFollowerSystem());
        $this->carrier(world: $near);

        $follower = $this->carrier();
        $follower->maxDistance = 30.0;
        $mesh = $this->world->getComponent(1, MeshRenderer::class);
        $this->system->view()->setEye(new Vec3(500.0, 0.0, 0.0));

        for ($i = 0; $i < 120; $i++) {
            $near->update(self::DT);
            $this->world->update(self::DT);
            self::assertSame($this->position(1, $near)->toArray(), $this->position()->toArray());
        }
        self::assertTrue($follower->far);
        self::assertFalse($mesh->visible);

        $this->system->view()->setEye(new Vec3(0.0, 0.0, 0.0));
        $this->world->update(self::DT);
        self::assertFalse($follower->far);
        self::assertTrue($mesh->visible);
    }

    public function testBeingOutOfTheFrustumAloneDoesNotHideIt(): void
    {
        $this->carrier()->maxDistance = 30.0;
        // A camera close by, looking away.
        $this->system->view()->set(
            Mat4::lookAt(new Vec3(0.0, 2.0, 5.0), new Vec3(0.0, 2.0, 50.0), new Vec3(0.0, 1.0, 0.0)),
            Mat4::perspective(deg2rad(60.0), 1.5, 0.1, 500.0),
        );
        $this->world->update(self::DT);

        self::assertTrue($this->world->getComponent(1, MeshRenderer::class)->visible);
    }

    /** A figure that drags the carrier: walking in front of it, blocking by its activator. */
    private function hauler(float $x): int
    {
        $entity = $this->world->createEntity();
        $entity->attach(new Transform3D(new Vec3($x, 0.0, 0.0)));
        $entity->attach(new GateActivator(width: 0.6, height: 1.8, depth: 0.6));

        return $entity->id;
    }

    public function testItDoesNotWaitForItsCrewButStillForEveryoneElse(): void
    {
        $follower = $this->carrier();
        $hauler = $this->hauler(1.5);
        $handle = $this->world->createEntity();
        $handle->attach(new Transform3D(new Vec3(1.2, 0.5, 0.0), parentEntityId: $hauler));
        $handle->attach(new RouteObstacle(0.2, 0.2, 0.2));

        $this->elapse(1.0);
        self::assertSame(0.0, $this->position()->x, 'blocked by its own hauler without a crew');

        $follower->addCrew($hauler);
        $follower->addCrew($hauler);
        self::assertSame([$hauler], $follower->crew);
        $this->person(8.0, 0.0);
        $this->elapse(10.0);
        self::assertTrue($follower->isBlocked());
        self::assertGreaterThan(5.0, $this->position()->x);
        self::assertLessThan(8.0 - 0.4 - self::MARGIN - 1.0 + 1e-6, $this->position()->x);
    }

    public function testTheCrewOfOneCarrierIsInTheWayOfAnother(): void
    {
        $first = $this->carrier();
        $hauler = $this->hauler(10.0);
        $first->addCrew($hauler);
        $second = $this->carrier();

        // The first drives through its own crew member, the second waits for it.
        $first->clock = 3.0;    // 6 m along, its crew member 4 m ahead of it
        $this->elapse(8.0);
        self::assertEqualsWithDelta(20.0, $this->position(1)->x, 1e-6);
        self::assertTrue($second->isBlocked());
        self::assertLessThan(10.0, $this->position(3)->x);
    }

    public function testTheIdOfAGoneCrewMemberIsNotInheritedByAStranger(): void
    {
        $follower = $this->carrier();
        $hauler = $this->hauler(12.0);
        $follower->addCrew($hauler);
        $this->elapse(0.5);

        $this->world->destroyEntity($hauler);
        $stranger = $this->person(8.0, 0.0);
        self::assertSame($hauler, $stranger, 'the world reuses ids');
        $this->elapse(10.0);

        self::assertSame([], $follower->crew);
        self::assertTrue($follower->isBlocked());
        self::assertLessThan(8.0 - 0.4 - self::MARGIN - 1.0 + 1e-6, $this->position()->x);
    }

    public function testTheCrewIsSavedWithTheFollower(): void
    {
        $follower = $this->carrier();
        $hauler = $this->hauler(1.5);
        $follower->addCrew($hauler);
        $this->elapse(1.0);

        $serializer = new AttributeSerializer();
        $json = json_encode($serializer->toArray($follower), JSON_THROW_ON_ERROR);
        $loaded = $serializer->fromArray(json_decode($json, true, 16, JSON_THROW_ON_ERROR), RouteFollower::class);
        $this->world->detachComponent(1, RouteFollower::class);
        $this->world->attachComponent(1, $loaded);
        $before = $this->position()->x;
        $this->elapse(1.0);

        self::assertInstanceOf(RouteFollower::class, $loaded);
        self::assertTrue($loaded->isCrew($hauler));
        self::assertFalse($loaded->isBlocked());
        self::assertGreaterThan($before, $this->position()->x);
    }

    public function testADestroyedFollowerLetsGoOfItsGate(): void
    {
        $gate = $this->world->createEntity();
        $gate->attach(new Transform3D(new Vec3(3.0, 0.0, 0.0), Quaternion::fromAxisAngle(new Vec3(0.0, 1.0, 0.0), M_PI / 2.0)));
        $gate->attach($shutter = new RollerShutter(4.0, 3.0));
        $carrier = $this->world->createEntity();
        $carrier->attach(new Transform3D());
        $carrier->attach(new RouteFollower([new Vec3(0.0, 0.0, 0.0), new Vec3(20.0, 0.0, 0.0)], width: 1.0, length: 2.0));

        $this->world->update(self::DT);
        self::assertTrue($shutter->isHeld());
        $this->world->destroyEntity($carrier->id);
        $this->world->update(self::DT);
        self::assertFalse($shutter->isHeld());
    }
}
