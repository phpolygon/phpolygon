<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPolygon\Component\BoxCollider3D;
use PHPolygon\Component\CharacterController3D;
use PHPolygon\Component\Health;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\RollerShutter;
use PHPolygon\Component\RollerShutterLeaf;
use PHPolygon\Component\RollerShutterObstruction;
use PHPolygon\Component\RollerShutterState;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Event\EventDispatcher;
use PHPolygon\Event\RollerShutterCrushed;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\Prefab\Door\DoorBuilder;
use PHPolygon\Prefab\Door\DoorMaterials;
use PHPolygon\Prefab\Door\PortcullisBuilder;
use PHPolygon\Scene\SceneBuilder;
use PHPolygon\System\RollerShutterSystem;
use PHPUnit\Framework\TestCase;

/** A portcullis is the roller gate's state machine with a rigid leaf: same triggers, same bodies policy, a leaf that slides. */
final class PortcullisTest extends TestCase
{
    private const float DT = 1.0 / 60.0;

    private World $world;
    private RollerShutter $gate;
    private int $id;
    /** @var list<RollerShutterCrushed> */
    private array $crushed = [];

    private function build(?PortcullisBuilder $builder = null): void
    {
        $this->world = new World();
        $events = new EventDispatcher();
        $events->listen(RollerShutterCrushed::class, function (RollerShutterCrushed $e): void {
            $this->crushed[] = $e;
        });
        $this->world->addSystem(new RollerShutterSystem($events));
        $scene = new SceneBuilder();
        ($builder ?? DoorBuilder::portcullis(3.0, 3.0, openSpeed: 1.5, approachRadius: 2.0))->withPrefix('Keep')->build(
            $scene,
            new Vec3(0.0, 1.5, 0.0),
            Quaternion::fromAxisAngle(new Vec3(0.0, 1.0, 0.0), 0.0),
            new DoorMaterials(panel: 'iron', frame: 'stone'),
        );
        $ids = $scene->materialize($this->world);
        self::assertArrayHasKey('Keep_Portcullis', $ids);
        $this->id = $ids['Keep_Portcullis'];
        $this->gate = $this->world->getComponent($this->id, RollerShutter::class);
    }

    private function run_(float $seconds): void
    {
        for ($i = 0, $n = (int) round($seconds / self::DT); $i < $n; $i++) {
            $this->world->update(self::DT);
        }
    }

    private function walker(float $z, float $height = 1.8): Transform3D
    {
        $t = new Transform3D(position: new Vec3(0.0, $height / 2.0, $z));
        $c = new CharacterController3D(height: $height, radius: 0.3);
        $c->isGrounded = true;
        $this->world->createEntity()->attach($t)->attach($c);

        return $t;
    }

    public function testTheBuilderMakesOneEntityWithARigidLeafAndTheSameComponentAsTheRollerGate(): void
    {
        $this->build();
        self::assertSame(RollerShutterLeaf::Portcullis, $this->gate->leaf);
        $mesh = $this->world->getComponent($this->id, MeshRenderer::class);
        self::assertStringStartsWith('portcullis_', $mesh->meshId);
        self::assertTrue(MeshRegistry::has($mesh->meshId));
        $data = MeshRegistry::get($mesh->meshId);
        self::assertGreaterThan(0, count($data->indices));
        $box = $this->world->getComponent($this->id, BoxCollider3D::class);
        self::assertEqualsWithDelta(3.0, $box->size->y, 1e-9, 'closed: the whole opening is solid');
        self::assertFalse($box->isTrigger);
        // Roller gates are untouched by the new field.
        self::assertSame(RollerShutterLeaf::Slats, (new RollerShutter())->leaf);
    }

    public function testItOpensOnApproachSlidesWithoutChangingMeshAndClosesAgain(): void
    {
        $this->build();
        $mesh = $this->world->getComponent($this->id, MeshRenderer::class);
        $leaf = $mesh->meshId;
        $transform = $this->world->getComponent($this->id, Transform3D::class);
        $floor = $transform->position->y;
        $this->walker(1.0);
        $this->run_(0.5);
        self::assertGreaterThan(0.0, $this->gate->lift);
        self::assertSame($leaf, $mesh->meshId, 'a rigid leaf is the same mesh at every height');
        self::assertEqualsWithDelta($floor + $this->gate->lift, $transform->position->y, 1e-9, 'it slides up');
        $this->run_(2.5);
        self::assertSame(RollerShutterState::Open, $this->gate->state);
        self::assertTrue($mesh->visible, 'drawn above the opening unless hideWhenOpen');
        self::assertTrue($this->world->getComponent($this->id, BoxCollider3D::class)->isTrigger, 'open: nothing to collide with');
    }

    public function testHideWhenOpenHidesTheLeafOnlyOnceItIsAllTheWayUp(): void
    {
        $this->build(DoorBuilder::portcullis(3.0, 3.0, openSpeed: 1.5, approachRadius: 2.0)->configure(static function (RollerShutter $g): void {
            $g->hideWhenOpen = true;
        }));
        $mesh = $this->world->getComponent($this->id, MeshRenderer::class);
        $this->walker(1.0);
        $this->run_(0.5);
        self::assertTrue($mesh->visible);
        $this->run_(2.5);
        self::assertFalse($mesh->visible);
    }

    public function testTheBodyPoliciesAreTheRollerGatesAReversingLeafNeverComesDownOnAnyone(): void
    {
        $this->build();
        $body = $this->walker(0.0);
        $this->run_(3.0);
        self::assertSame(RollerShutterState::Open, $this->gate->state);
        $this->run_(5.0);
        self::assertSame(RollerShutterState::Open, $this->gate->state, 'someone stands in the gateway: it stays up');
        $body->position = new Vec3(0.0, 0.9, 6.0);
        $this->run_(6.0);
        self::assertSame(RollerShutterState::Closed, $this->gate->state);
        self::assertSame([], $this->crushed);
    }

    public function testACrushingPortcullisCatchesABodyAndHurtsIt(): void
    {
        $this->build(DoorBuilder::portcullis(3.0, 3.0, openSpeed: 1.5, approachRadius: 2.0)->configure(static function (RollerShutter $g): void {
            $g->obstruction = RollerShutterObstruction::Crush;
            $g->proximity = false;
            $g->command = true;
            $g->restOpen = false;
            $g->crushDamage = 5.0;
        }));
        $health = new Health(100);
        $entity = $this->world->createEntity();
        $entity->attach(new Transform3D(position: new Vec3(0.0, 0.9, 0.0)))->attach(new CharacterController3D(height: 1.8, radius: 0.3))->attach($health);
        $this->gate->hold('test');
        $this->run_(3.0);
        self::assertSame(RollerShutterState::Open, $this->gate->state);
        $this->gate->release('test');
        $this->gate->delayLeft = 0.0;
        $this->gate->closeDelay = 0.0;
        $this->run_(4.0);
        self::assertNotSame([], $this->crushed, 'the leaf came down through a body');
        self::assertLessThan(100, $health->hp);
    }

    public function testTheBuilderRefusesATiltedTurnAndNonsense(): void
    {
        $this->world = new World();
        $this->expectException(\InvalidArgumentException::class);
        DoorBuilder::portcullis()->build(new SceneBuilder(), new Vec3(0, 1, 0), Quaternion::fromAxisAngle(new Vec3(1.0, 0.0, 0.0), 0.5), new DoorMaterials(panel: 'a', frame: 'b'));
    }

    public function testTheLeafIsAGridOfBarsAndRailsWithSpikes(): void
    {
        $gate = new RollerShutter(3.0, 3.0, 0.1);
        $gate->leaf = RollerShutterLeaf::Portcullis;
        $mesh = \PHPolygon\Geometry\RollerShutterMesh::portcullis($gate);
        $bounds = $mesh->bounds();
        self::assertEqualsWithDelta(-1.5, $bounds['min']->x, 1e-6);
        self::assertEqualsWithDelta(1.5, $bounds['max']->x, 1e-6);
        self::assertEqualsWithDelta(0.0, $bounds['min']->y, 1e-6, 'spikes reach the bottom edge');
        self::assertEqualsWithDelta(3.0, $bounds['max']->y, 1e-6);

        $blunt = clone $gate;
        $blunt->spikeHeight = 0.0;
        self::assertGreaterThan(0.0, \PHPolygon\Geometry\RollerShutterMesh::portcullis($blunt)->bounds()['min']->y + 1.0, 'blunt bars stand at the bottom edge');
        self::assertNotSame(\PHPolygon\Geometry\RollerShutterMesh::leafId($gate), \PHPolygon\Geometry\RollerShutterMesh::leafId($blunt));
    }
}
