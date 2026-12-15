<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPUnit\Framework\TestCase;
use PHPolygon\Component\CharacterController3D;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\RouteFollower;
use PHPolygon\Component\Transform3D;
use PHPolygon\Component\TransportItem;
use PHPolygon\Component\TransportRun;
use PHPolygon\ECS\Serializer\AttributeSerializer;
use PHPolygon\ECS\World;
use PHPolygon\Event\EventDispatcher;
use PHPolygon\Event\TransportDelivered;
use PHPolygon\Math\Vec3;
use PHPolygon\System\RouteFollowerSystem;
use PHPolygon\System\Transform3DSystem;
use PHPolygon\Transport\TransportEquipment;
use PHPolygon\Transport\TransportPhase;
use PHPolygon\Transport\TransportTier;

final class TransportRunTest extends TestCase
{
    private const float DT = 1.0 / 60.0;

    private EventDispatcher $events;
    private int $arrived = 0;

    private function world(?int $total = 7): World
    {
        $this->events = new EventDispatcher();
        $this->arrived = 0;
        $this->events->listen(TransportDelivered::class, function (TransportDelivered $e): void {
            $this->arrived += $e->count;
        });
        $world = new World();
        $world->addSystem(new RouteFollowerSystem($this->events));
        $world->addSystem(new Transform3DSystem());

        $carrier = $world->createEntity();
        $carrier->attach(new Transform3D());
        $carrier->attach(new RouteFollower([new Vec3(0.0, 0.0, 0.0), new Vec3(0.0, 0.0, 6.0)], width: 1.0, length: 1.5));
        $carrier->attach($run = new TransportRun(
            new TransportEquipment(capacity: 1, loadSeconds: 1.0, unloadSeconds: 1.0, speed: 1.5),
            new TransportEquipment(capacity: 3, loadSeconds: 0.5, unloadSeconds: 0.5, speed: 3.0),
            totalItems: $total,
        ));
        $run->setSlots(
            [new Vec3(-2.0, 0.0, 0.0), new Vec3(-2.0, 0.5, 0.0), new Vec3(-2.0, 1.0, 0.0)],
            [new Vec3(0.0, 1.0, 0.3), new Vec3(0.0, 1.0, 0.0), new Vec3(0.0, 1.0, -0.3)],
            [new Vec3(2.0, 0.0, 6.0), new Vec3(2.0, 0.5, 6.0), new Vec3(2.0, 1.0, 6.0)],
        );
        $transform = $carrier->get(Transform3D::class);
        for ($i = 0; $i < 3; $i++) {
            $item = $world->createEntity();
            $item->attach($child = new Transform3D());
            $item->attach(new MeshRenderer('box', 'mat'));
            $item->attach(new TransportItem());
            $transform->addChild($child, $item->id, $carrier->id);
        }

        return $world;
    }

    private function elapse(World $world, float $seconds): void
    {
        for ($i = (int) round($seconds / self::DT); $i > 0; $i--) {
            $world->update(self::DT);
        }
    }

    private function runOf(World $world): TransportRun
    {
        return $world->getComponent(1, TransportRun::class);
    }

    private function itemAt(World $world, int $id): Vec3
    {
        return $world->getComponent($id, Transform3D::class)->getWorldPosition();
    }

    private function assertVec(Vec3 $expected, Vec3 $actual, float $delta = 1e-6): void
    {
        self::assertEqualsWithDelta($expected->x, $actual->x, $delta);
        self::assertEqualsWithDelta($expected->y, $actual->y, $delta);
        self::assertEqualsWithDelta($expected->z, $actual->z, $delta);
    }

    public function testCargoGoesFromTheSourceOverTheCarrierToTheDestination(): void
    {
        $world = $this->world();
        $run = $this->runOf($world);

        $this->elapse($world, 0.5);
        // Manual: one item, half way from its source slot to its carrier slot.
        self::assertSame(TransportPhase::Load, $run->state()?->phase);
        $this->assertVec(new Vec3(-1.0, 0.5, 0.15), $this->itemAt($world, 2), 0.05);
        self::assertFalse($world->getComponent(3, MeshRenderer::class)->visible, 'no second item on a one-item trip');

        $this->elapse($world, 2.5);
        self::assertSame(TransportPhase::Drive, $run->state()?->phase);
        $carrier = $world->getComponent(1, Transform3D::class)->position;
        $this->assertVec($carrier->add(new Vec3(0.0, 1.0, 0.3)), $this->itemAt($world, 2));

        // 1 s load + 4 s drive + 1 s unload, then on the way back.
        $this->elapse($world, 4.0);
        self::assertSame(TransportPhase::Return, $run->state()?->phase);
        self::assertSame(1, $run->delivered());
        $this->assertVec(new Vec3(2.0, 0.0, 6.0), $this->itemAt($world, 2));
    }

    public function testEveryItemArrivesOnceAndTheRunEndsAtTheSource(): void
    {
        $world = $this->world();
        $this->runOf($world)->tier = TransportTier::Machine;

        $this->elapse($world, 40.0);

        self::assertSame(7, $this->runOf($world)->delivered());
        self::assertSame(7, $this->arrived);
        self::assertSame(TransportPhase::Done, $this->runOf($world)->state()?->phase);
        self::assertEqualsWithDelta(0.0, $world->getComponent(1, Transform3D::class)->position->z, 1e-9);
        self::assertFalse($world->getComponent(2, MeshRenderer::class)->visible);
    }

    public function testANewTierTakesOverWhenTheRunningTripIsOver(): void
    {
        $world = $this->world();
        $run = $this->runOf($world);
        $this->elapse($world, 3.0);

        $run->useTier(TransportTier::Machine);
        $this->elapse($world, 3.0);
        self::assertSame(TransportTier::Manual, $run->tier);
        $last = $world->getComponent(1, Transform3D::class)->position->z;

        // The manual trip takes 10 s.
        for ($i = 0; $i < 300; $i++) {
            $world->update(self::DT);
            $z = $world->getComponent(1, Transform3D::class)->position->z;
            self::assertLessThanOrEqual(3.0 * self::DT + 1e-9, abs($z - $last), 'no jump at the change');
            $last = $z;
        }
        self::assertSame(TransportTier::Machine, $run->tier);
        self::assertSame(1, $run->deliveredBefore);
        self::assertSame(3, $run->state()?->cargo);
        $this->elapse($world, 40.0);
        self::assertSame(7, $run->delivered());
        self::assertSame(7, $this->arrived);
    }

    public function testTheTierChosenBeforeDepartureAppliesAtOnce(): void
    {
        $world = $this->world();
        $this->runOf($world)->useTier(TransportTier::Machine);
        $world->update(self::DT);

        self::assertSame(TransportTier::Machine, $this->runOf($world)->tier);
        self::assertSame(3, $this->runOf($world)->state()?->cargo);
    }

    public function testAPersonOnTheRouteHoldsTheCargoWhereItIs(): void
    {
        $world = $this->world();
        $person = $world->createEntity();
        $person->attach(new Transform3D(new Vec3(0.0, 0.9, 4.0)));
        $person->attach(new CharacterController3D(height: 1.8, radius: 0.4));

        $this->elapse($world, 20.0);
        self::assertSame(TransportPhase::Drive, $this->runOf($world)->state()?->phase);
        self::assertSame(0, $this->arrived);
        self::assertLessThanOrEqual(4.0 - 0.4 - 0.5 - 0.75 + 1e-6, $world->getComponent(1, Transform3D::class)->position->z);

        $world->destroyEntity($person->id);
        $this->elapse($world, 6.0);
        self::assertSame(1, $this->arrived);
    }

    public function testTheTopItemLeavesTheCarrierFirstAlsoAfterALoad(): void
    {
        $world = $this->world(3);
        $this->runOf($world)->tier = TransportTier::Machine;
        // 1.5 s loading, 2 s driving, then the first third of the unloading.
        $this->elapse($world, 3.75);

        $serializer = new AttributeSerializer();
        $copy = $this->world(3);
        foreach ([RouteFollower::class, TransportRun::class] as $class) {
            $json = json_encode($serializer->toArray($world->getComponent(1, $class)), JSON_THROW_ON_ERROR);
            $copy->detachComponent(1, $class);
            $copy->attachComponent(1, $serializer->fromArray(json_decode($json, true, 16, JSON_THROW_ON_ERROR), $class));
        }
        $copy->update(0.0);

        foreach ([$world, $copy] as $each) {
            self::assertSame(2, $this->runOf($each)->state()?->handling);
            // Items 2 and 3 (slots 0 and 1) still ride, item 4 (slot 2) is on its way down.
            $carrier = $each->getComponent(1, Transform3D::class)->position;
            $rotation = $each->getComponent(1, Transform3D::class)->rotation;
            $this->assertVec($carrier->add($rotation->rotateVec3(new Vec3(0.0, 1.0, 0.3))), $this->itemAt($each, 2));
            $this->assertVec($carrier->add($rotation->rotateVec3(new Vec3(0.0, 1.0, 0.0))), $this->itemAt($each, 3));
        }
        $this->elapse($copy, 1.5);
        // All down: the carrier's top item is at the bottom of the destination stack.
        $this->assertVec(new Vec3(2.0, 0.0, 6.0), $this->itemAt($copy, 4));
        $this->assertVec(new Vec3(2.0, 1.0, 6.0), $this->itemAt($copy, 2));
    }

    public function testALoadedSaveRestoresCarrierCargoAndCountsExactly(): void
    {
        $world = $this->world();
        $this->runOf($world)->useTier(TransportTier::Machine);
        $this->elapse($world, 7.3);
        $this->runOf($world)->useTier(TransportTier::Manual);
        $this->elapse($world, 0.9);

        $serializer = new AttributeSerializer();
        $copy = $this->world();
        foreach ([RouteFollower::class, TransportRun::class] as $class) {
            $json = json_encode($serializer->toArray($world->getComponent(1, $class)), JSON_THROW_ON_ERROR);
            $copy->detachComponent(1, $class);
            $copy->attachComponent(1, $serializer->fromArray(json_decode($json, true, 16, JSON_THROW_ON_ERROR), $class));
        }

        for ($i = 0; $i < 1800; $i++) {
            $world->update(self::DT);
            $copy->update(self::DT);
            foreach ([1, 2, 3, 4] as $id) {
                self::assertSame(
                    $world->getComponent($id, Transform3D::class)->position->toArray(),
                    $copy->getComponent($id, Transform3D::class)->position->toArray(),
                    "entity $id, tick $i",
                );
            }
            self::assertEquals($this->runOf($world)->state(), $this->runOf($copy)->state(), "tick $i");
            self::assertSame($this->runOf($world)->delivered(), $this->runOf($copy)->delivered(), "tick $i");
        }
        self::assertSame(7, $this->runOf($copy)->delivered());
    }
}
