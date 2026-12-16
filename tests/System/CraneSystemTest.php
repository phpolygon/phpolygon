<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPolygon\Component\Crane;
use PHPolygon\Component\CranePart;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\Serializer\AttributeSerializer;
use PHPolygon\ECS\World;
use PHPolygon\Event\CraneDelivered;
use PHPolygon\Event\CraneLifted;
use PHPolygon\Event\EventDispatcher;
use PHPolygon\Math\Vec3;
use PHPolygon\Scene\SceneBuilder;
use PHPolygon\System\CraneSystem;
use PHPolygon\Transport\CraneCycle;
use PHPUnit\Framework\TestCase;

final class CraneSystemTest extends TestCase
{
    private const float DT = 1.0 / 20.0;

    public function testACycleIsContinuousCarriesBetweenPickAndDropAndTravelsHigh(): void
    {
        $cycle = new CraneCycle(new Vec3(0.0, 8.0, 0.0), new Vec3(4.0, 1.0, 2.0), new Vec3(-3.0, 3.0, 6.0), safeHeight: 8.0);
        $last = $cycle->pose(0.0)['position'];
        $highestTravel = [];
        for ($t = 0.0; $t <= $cycle->duration + 0.5; $t += 0.02) {
            $pose = $cycle->pose($t);
            $p = $pose['position'];
            self::assertLessThan(0.1, abs($p->x - $last->x) + abs($p->y - $last->y) + abs($p->z - $last->z), "at $t");
            if ($pose['phase'] === CraneCycle::TRAVELLING) {
                $highestTravel[] = $p->y;
            }
            self::assertSame($t >= $cycle->liftedAt && $t < $cycle->deliveredAt, $pose['carrying']);
            $last = $p;
        }
        self::assertSame(8.0, min($highestTravel), 'it travels high');
        $end = $cycle->pose($cycle->duration)['position'];
        self::assertSame([-3.0, 8.0, 6.0], [$end->x, $end->y, $end->z]);
    }

    public function testTheSystemMovesThePartsAndReportsLiftAndDelivery(): void
    {
        $events = new EventDispatcher();
        $log = [];
        $events->listen(CraneLifted::class, function (CraneLifted $e) use (&$log): void {
            $log[] = "lifted {$e->tag}";
        });
        $events->listen(CraneDelivered::class, function (CraneDelivered $e) use (&$log): void {
            $log[] = "delivered {$e->tag}";
        });
        $world = new World();
        $world->addSystem(new CraneSystem($events));
        $bridge = $world->createEntity()->attach(new Transform3D());
        $trolley = $world->createEntity()->attach(new Transform3D(new Vec3(0.0, 10.0, 0.0)));
        $hook = $world->createEntity()->attach(new Transform3D());
        $rope = $world->createEntity()->attach(new Transform3D());
        $load = $world->createEntity()->attach(new Transform3D())->attach(new MeshRenderer('container', 'red', visible: false));
        $crane = new Crane();
        $crane->bridge = $bridge->id;
        $crane->trolley = $trolley->id;
        $crane->hook = $hook->id;
        $crane->rope = $rope->id;
        $crane->load = $load->id;
        $world->createEntity()->attach($crane);

        $world->update(self::DT);
        self::assertFalse($crane->busy());
        self::assertEqualsWithDelta(-2.0, $hook->get(Transform3D::class)->position->y, 1e-9, 'hook below the trolley at the safe height');
        self::assertEqualsWithDelta(2.0, $rope->get(Transform3D::class)->scale->y, 1e-9);

        $crane->request(new Vec3(4.0, 1.0, 2.0), new Vec3(-3.0, 3.0, 6.0), 'a');
        $crane->request(new Vec3(-3.0, 3.0, 6.0), new Vec3(0.0, 0.0, 0.0), 'b');
        $sawLoad = false;
        for ($i = 0; $i < 2000 && $crane->busy(); $i++) {
            $world->update(self::DT);
            $sawLoad = $sawLoad || $load->get(MeshRenderer::class)->visible;
        }
        self::assertFalse($crane->busy());
        self::assertTrue($sawLoad);
        self::assertFalse($load->get(MeshRenderer::class)->visible);
        self::assertSame(['lifted a', 'delivered a', 'lifted b', 'delivered b'], $log);
        self::assertEqualsWithDelta(0.0, $trolley->get(Transform3D::class)->position->x, 1e-9);
        self::assertEqualsWithDelta(0.0, $bridge->get(Transform3D::class)->position->z, 1e-9);
        self::assertSame(10.0, $trolley->get(Transform3D::class)->position->y, 'only the travel axis is written');

        $log = [];
        $crane->request(new Vec3(1.0, 0.0, 0.0), new Vec3(2.0, 0.0, 0.0), 'c');
        $world->update(1000.0);
        self::assertSame(['lifted c', 'delivered c'], $log, 'one long step still reports both, in order');
    }

    public function testADeclaredCraneFindsItsPartsByTheirMarkers(): void
    {
        $builder = new SceneBuilder();
        $root = $builder->entity('crane')->with(new Transform3D())->with(new Crane());
        $bridge = $root->child('bridge')->with(new Transform3D())->with(new CranePart(CranePart::BRIDGE));
        $trolley = $bridge->child('trolley')->with(new Transform3D(new Vec3(0.0, 10.0, 0.0)))->with(new CranePart(CranePart::TROLLEY));
        $trolley->child('hook')->with(new Transform3D())->with(new CranePart(CranePart::HOOK));
        $world = new World();
        $world->addSystem(new CraneSystem());
        $ids = $builder->materialize($world);
        $crane = $world->getComponent($ids['crane'], Crane::class);
        self::assertInstanceOf(Crane::class, $crane);
        $crane->request(new Vec3(4.0, 1.0, 2.0), new Vec3(-3.0, 3.0, 6.0));
        for ($i = 0; $i < 2000 && $crane->busy(); $i++) {
            $world->update(self::DT);
        }
        $at = static fn (string $name): Vec3 => $world->getComponent($ids[$name], Transform3D::class)->position;
        self::assertEqualsWithDelta(6.0, $at('bridge')->z, 1e-9);
        self::assertEqualsWithDelta(-3.0, $at('trolley')->x, 1e-9);
        self::assertEqualsWithDelta(-2.0, $at('hook')->y, 1e-9);
    }

    public function testAJobWithNothingToDoBeforeTheGripStillReportsTheLift(): void
    {
        $events = new EventDispatcher();
        $log = [];
        $events->listen(CraneLifted::class, function () use (&$log): void {
            $log[] = 'lifted';
        });
        $events->listen(CraneDelivered::class, function () use (&$log): void {
            $log[] = 'delivered';
        });
        $world = new World();
        $world->addSystem(new CraneSystem($events));
        $crane = new Crane();
        $crane->gripSeconds = 0.0;
        $world->createEntity()->attach($crane);
        $crane->request(new Vec3(0.0, 8.0, 0.0), new Vec3(1.0, 8.0, 0.0));
        $world->update(self::DT);
        self::assertSame(['lifted'], $log);
        $crane->request(new Vec3(1.0, 8.0, 0.0), new Vec3(1.0, 8.0, 0.0), 'nothing');
        for ($i = 0; $i < 200 && $crane->busy(); $i++) {
            $world->update(self::DT);
        }
        self::assertSame(['lifted', 'delivered', 'lifted', 'delivered'], $log);
        self::assertSame(8.0, $crane->position->y);
    }

    public function testItSurvivesTheSerializer(): void
    {
        $world = new World();
        $world->addSystem(new CraneSystem());
        $crane = new Crane();
        $crane->railHeight = 14.0;
        $crane->position = new Vec3(1.0, 12.0, 3.0);
        $world->createEntity()->attach($crane);
        $crane->request(new Vec3(2.0, 0.0, 0.0), new Vec3(3.0, 0.0, 0.0));
        $world->update(self::DT);
        $midway = $crane->position;
        $serializer = new AttributeSerializer();
        $back = $serializer->fromArray($serializer->toArray($crane), Crane::class);
        self::assertInstanceOf(Crane::class, $back);
        self::assertSame(14.0, $back->railHeight);
        self::assertEqualsWithDelta($midway->z, $back->position->z, 1e-9, 'mid-job: the hook stays where it was');
        self::assertFalse($back->busy());
    }
}
