<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Prefab\Door;

use PHPUnit\Framework\TestCase;
use PHPolygon\Component\BoxCollider3D;
use PHPolygon\Component\GateActivator;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\RollerShutter;
use PHPolygon\Component\RollerShutterObstruction;
use PHPolygon\Component\RollerShutterSides;
use PHPolygon\Component\RollerShutterState;
use PHPolygon\Component\Signals;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\Serializer\AttributeSerializer;
use PHPolygon\ECS\World;
use PHPolygon\Geometry\MeshData;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Geometry\RollerShutterMesh;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\Prefab\Door\DoorBuilder;
use PHPolygon\Prefab\Door\DoorMaterials;
use PHPolygon\Scene\Layout\Opening;
use PHPolygon\Scene\PrefabRegistry;
use PHPolygon\Scene\Scene;
use PHPolygon\Scene\SceneBuilder;
use PHPolygon\Scene\SceneFrame;
use PHPolygon\Scene\Transpiler\JsonSceneLoader;
use PHPolygon\Scene\Transpiler\PhpCodeGenerator;
use PHPolygon\Scene\Transpiler\SceneTranspiler;
use PHPolygon\System\RollerShutterSystem;

final class RollerShutterBuilderTest extends TestCase
{
    private DoorMaterials $materials;

    protected function setUp(): void
    {
        $this->materials = new DoorMaterials(panel: 'slats', frame: 'casing');
    }

    public function testTwoEntitiesUnderThePrefix(): void
    {
        $builder = new SceneBuilder();
        $result = DoorBuilder::rollerShutter()->withPrefix('Dock')->withFrame(0.12, 0.2)
            ->build($builder, new Vec3(0.0, 2.0, 0.0), Quaternion::identity(), $this->materials);

        self::assertSame(2, $result->entityCount);
        self::assertSame(['Dock_Shutter', 'Dock_ShutterHousing'], $result->entityNames);
        self::assertCount(2, $builder->getDeclarations());

        $world = new World();
        $ids = $builder->materialize($world);
        $curtain = $world->getComponent($ids['Dock_Shutter'], MeshRenderer::class);
        $housing = $world->getComponent($ids['Dock_ShutterHousing'], MeshRenderer::class);
        self::assertSame('slats', $curtain->materialId);
        self::assertSame('casing', $housing->materialId);
        self::assertTrue(MeshRegistry::has($curtain->meshId));

        // Drum above the 4 m opening, rails beside it.
        $mesh = MeshRegistry::get($housing->meshId);
        self::assertNotNull($mesh);
        ['min' => $min, 'max' => $max] = $mesh->bounds();
        self::assertEqualsWithDelta([-2.12, 0.0, -0.225], [$min->x, $min->y, $min->z], 1e-9);
        self::assertEqualsWithDelta([2.12, 4.45, 0.225], [$max->x, $max->y, $max->z], 1e-9);
    }

    public function testAnOpeningGivesPlaceSizeAndTurn(): void
    {
        $yaw = deg2rad(18.0);
        $opening = (new Opening('gate', new Vec3(3.0, 1.0, 4.0), new Vec3(sin($yaw), 0.0, cos($yaw)), 6.0, 5.0));
        $builder = new SceneBuilder();
        DoorBuilder::rollerShutter()->buildAt($builder, $opening, $this->materials);
        $world = new World();
        $ids = $builder->materialize($world);

        $shutter = $world->getComponent($ids['_Shutter'], RollerShutter::class);
        $transform = $world->getComponent($ids['_Shutter'], Transform3D::class);
        self::assertSame(6.0, $shutter->width);
        self::assertSame(5.0, $shutter->height);
        self::assertEqualsWithDelta([3.0, 1.0, 4.0], [$transform->position->x, $transform->position->y, $transform->position->z], 1e-9);
        $across = $transform->rotation->rotateVec3(new Vec3(1.0, 0.0, 0.0));
        self::assertEqualsWithDelta([$opening->across()->x, $opening->across()->z], [$across->x, $across->z], 1e-9);
    }

    public function testASceneFrameTurnsTheGateAsAWhole(): void
    {
        $builder = new SceneBuilder();
        $mark = SceneFrame::mark($builder);
        DoorBuilder::rollerShutter()->build($builder, new Vec3(0.0, 2.0, 5.0), Quaternion::identity(), $this->materials);
        (new SceneFrame(new Vec3(10.0, 1.0, 0.0), M_PI / 2.0))->place($builder, $mark);
        $world = new World();
        $world->addSystem(new RollerShutterSystem());
        $ids = $builder->materialize($world);
        $world->getComponent($ids['_Shutter'], RollerShutter::class)->hold();
        $world->update(1.0);

        $position = $world->getComponent($ids['_Shutter'], Transform3D::class)->position;
        self::assertEqualsWithDelta([15.0, 2.0, 0.0], [$position->x, $position->y, $position->z], 1e-9);
    }

    public function testATiltedOrImpossibleGateIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DoorBuilder::rollerShutter()->build(
            new SceneBuilder(),
            Vec3::zero(),
            Quaternion::fromAxisAngle(new Vec3(1.0, 0.0, 0.0), 0.3),
            $this->materials,
        );
    }

    public function testTheDrumHasToHideTheCurtain(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DoorBuilder::rollerShutter()
            ->configure(static function (RollerShutter $s): void {
                $s->drumHeight = 0.1;
            })
            ->build(new SceneBuilder(), Vec3::zero(), Quaternion::identity(), $this->materials);
    }

    public function testCurtainAndHousingFaceOutwardsWithMetricUvs(): void
    {
        $shutter = new RollerShutter(width: 6.0, height: 3.0);
        $shutter->railWidth = 0.1;
        foreach ([RollerShutterMesh::curtain(6.0, 0.2, 0.06, 7), RollerShutterMesh::housing($shutter)] as $mesh) {
            $this->assertWoundOutwards($mesh);
        }

        $curtain = RollerShutterMesh::curtain(6.0, 0.2, 0.06, 7);
        ['min' => $min, 'max' => $max] = $curtain->bounds();
        self::assertEqualsWithDelta([-3.0, 0.0, -0.03], [$min->x, $min->y, $min->z], 1e-9);
        self::assertEqualsWithDelta([3.0, 1.4, 0.03], [$max->x, $max->y, $max->z], 1e-9);
        self::assertEqualsWithDelta(3.0, max($curtain->uvs), 1e-9, 'u in metres');
        self::assertSame(15, RollerShutterMesh::slatCount(3.0, 0.2), 'no sliver slat from rounding');
    }

    public function testSlatsShadeAsRoundedOnes(): void
    {
        $mesh = RollerShutterMesh::curtain(6.0, 0.2, 0.06, 2);
        $leaning = [];
        for ($i = 0, $n = count($mesh->normals); $i < $n; $i += 3) {
            if (abs($mesh->normals[$i + 1]) > 0.1 && abs($mesh->normals[$i + 2]) > 0.1) {
                $leaning[] = $mesh->normals[$i + 1] <=> 0.0;
                self::assertEqualsWithDelta(1.0, hypot($mesh->normals[$i + 1], $mesh->normals[$i + 2]), 1e-9);
            }
        }

        // One slat above the bottom bar: two faces across the passage, two corners down and two up each.
        self::assertSame([-1 => 4, 1 => 4], array_count_values($leaning));
    }

    private function assertWoundOutwards(MeshData $mesh): void
    {
        $v = $mesh->vertices;
        for ($t = 0, $n = count($mesh->indices); $t < $n; $t += 3) {
            [$a, $b, $c] = [$mesh->indices[$t] * 3, $mesh->indices[$t + 1] * 3, $mesh->indices[$t + 2] * 3];
            $u = new Vec3($v[$b] - $v[$a], $v[$b + 1] - $v[$a + 1], $v[$b + 2] - $v[$a + 2]);
            $w = new Vec3($v[$c] - $v[$a], $v[$c + 1] - $v[$a + 1], $v[$c + 2] - $v[$a + 2]);
            $normal = new Vec3($mesh->normals[$a], $mesh->normals[$a + 1], $mesh->normals[$a + 2]);
            self::assertGreaterThan(0.0, $u->cross($w)->dot($normal));
        }
    }

    // ─── Serialization ───────────────────────────────────────────────────

    public function testEveryPropertySurvivesTheJsonRoundTrip(): void
    {
        $shutter = new RollerShutter(5.0, 4.0, 0.08, 0.7, 0.4, true, 3.0);
        $shutter->openForGroups = ['freight'];
        $shutter->openForCharacters = false;
        $shutter->lift = 1.25;
        $shutter->source = 4;
        $shutter->proximity = false;
        $shutter->sides = RollerShutterSides::Back;
        $shutter->manual = true;
        $shutter->command = false;
        $shutter->holdChannel = 'dock';
        $shutter->locked = true;
        $shutter->openDelay = 0.4;
        $shutter->autoClose = false;
        $shutter->closeDelay = 7.0;
        $shutter->latched = true;
        $shutter->obstruction = RollerShutterObstruction::Crush;
        $shutter->clearance = 0.2;
        $shutter->blockForCharacters = false;
        $shutter->blockForGroups = ['freight'];
        $shutter->blockForRigidBodies = false;
        $shutter->crushDamage = 9.0;
        $serializer = new AttributeSerializer();
        foreach ([$shutter, new GateActivator(1.0, 2.0, 3.0, 'freight', false, false)] as $component) {
            /** @var array<string, mixed> $data */
            $data = json_decode(json_encode($serializer->toArray($component), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
            self::assertEquals($component, $serializer->fromArray($data, $component::class));
        }
        foreach ([RollerShutter::class, GateActivator::class] as $class) {
            self::assertEquals(new $class(), $serializer->fromArray(['_class' => $class], $class), 'a scene file may leave out any key');
        }
    }

    /** Scene JSON to generated PHP and back into a world, with every kind of setting changed. */
    public function testGeneratedSceneCodeKeepsEverySetting(): void
    {
        $class = 'GateGenerated' . bin2hex(random_bytes(4));
        $source = new SceneBuilder();
        DoorBuilder::rollerShutter(3.0, 2.5, 0.08, 0.7, 0.4, false, 3.5)
            ->withPrefix('A')
            ->withFrame(0.12, 0.2)
            ->configure(static function (RollerShutter $s): void {
                $s->proximity = false;
                $s->sides = RollerShutterSides::Back;
                $s->openForCharacters = false;
                $s->openForGroups = ['vehicle', 'npc'];
                $s->manual = true;
                $s->command = false;
                $s->holdChannel = 'dock';
                $s->locked = true;
                $s->openDelay = 0.5;
                $s->autoClose = false;
                $s->closeDelay = 7.0;
                $s->obstruction = RollerShutterObstruction::Crush;
                $s->clearance = 0.25;
                $s->blockForCharacters = false;
                $s->blockForGroups = ['freight'];
                $s->blockForRigidBodies = false;
                $s->crushDamage = 9.5;
                $s->latched = true;
            })
            ->build($source, new Vec3(1.0, 1.25, 2.0), Quaternion::identity(), $this->materials);
        $original = new World();
        $originalId = $source->materialize($original)['A_Shutter'];
        $expected = $original->getComponent($originalId, RollerShutter::class);

        $serializer = new AttributeSerializer();
        /** @var array<string, mixed> $data */
        $data = json_decode(json_encode($serializer->toArray($expected), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        $code = (new PhpCodeGenerator())->generate([
            'name' => 'gate',
            '_scene' => "PHPolygon\\Tests\\Generated\\{$class}",
            'entities' => [['name' => 'A_Shutter', 'components' => [$data]]],
        ]);
        eval(substr($code, strlen('<?php')));
        /** @var class-string<Scene> $fqcn */
        $fqcn = "PHPolygon\\Tests\\Generated\\{$class}";
        $builder = new SceneBuilder();
        (new $fqcn())->build($builder);
        $world = new World();
        $id = $builder->materialize($world)['A_Shutter'];

        // The generator prints floats with PHP's `precision`, so the last digits may differ.
        self::assertEqualsWithDelta(
            $serializer->toArray($expected),
            $serializer->toArray($world->getComponent($id, RollerShutter::class)),
            1e-9,
            $code,
        );
    }

    /** Through scene JSON, in a process state without any registered gate mesh. */
    public function testASceneFileBringsAWorkingGate(): void
    {
        $scene = new class () extends Scene {
            public function getName(): string
            {
                return 'gate';
            }

            public function build(SceneBuilder $builder): void
            {
                DoorBuilder::rollerShutter(3.3, 2.7)->withPrefix('A')->build(
                    $builder,
                    new Vec3(1.0, 1.35, 2.0),
                    Quaternion::fromAxisAngle(new Vec3(0.0, 1.0, 0.0), deg2rad(18.0)),
                    new DoorMaterials(panel: 'slats', frame: 'casing'),
                );
            }
        };
        $json = (new SceneTranspiler())->toJson($scene);
        MeshRegistry::clear();

        /** @var array<string, mixed> $data */
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $builder = new SceneBuilder();
        (new JsonSceneLoader())->load($builder, $data, new PrefabRegistry());
        $world = new World();
        $world->addSystem(new RollerShutterSystem());
        $ids = $builder->materialize($world);

        $world->update(0.1);
        $housing = $world->getComponent($ids['A_ShutterHousing'], MeshRenderer::class);
        self::assertTrue(MeshRegistry::has($housing->meshId), 'the system registers what the file refers to');
        $world->getComponent($ids['A_Shutter'], Signals::class)->set('open', true);
        $world->update(1.0);
        $curtain = $world->getComponent($ids['A_Shutter'], MeshRenderer::class);
        self::assertTrue(MeshRegistry::has($curtain->meshId));
        self::assertEqualsWithDelta(1.0, $world->getComponent($ids['A_Shutter'], Transform3D::class)->position->y, 1e-9);
    }

    public function testAGateSavedHalfOpenGoesOnFromThere(): void
    {
        $builder = new SceneBuilder();
        DoorBuilder::rollerShutter(4.0, 3.0)->build($builder, new Vec3(0.0, 1.5, 0.0), Quaternion::identity(), $this->materials);
        $world = new World();
        $world->addSystem(new RollerShutterSystem());
        $id = $builder->materialize($world)['_Shutter'];
        $world->getComponent($id, RollerShutter::class)->hold();
        $world->update(1.25);

        $serializer = new AttributeSerializer();
        $restored = new World();
        $restored->addSystem(new RollerShutterSystem());
        $entity = $restored->createEntity();
        foreach ([Transform3D::class, MeshRenderer::class, BoxCollider3D::class, RollerShutter::class, Signals::class] as $class) {
            /** @var array<string, mixed> $data */
            $data = json_decode(json_encode($serializer->toArray($world->getComponent($id, $class)), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
            $component = $serializer->fromArray($data, $class);
            if ($component instanceof Transform3D) {
                $component->worldMatrix = $component->getLocalMatrix();
            }
            $entity->attach($component);
        }
        $restored->update(0.0);

        $shutter = $restored->getComponent($entity->id, RollerShutter::class);
        self::assertSame(1.25, $shutter->lift);
        self::assertSame(0.0, $shutter->floorY);
        self::assertSame(RollerShutterState::Closing, $shutter->state, 'holds are run-time state; the game holds again');
        $restored->update(5.0);
        self::assertSame(0.0, $restored->getComponent($entity->id, Transform3D::class)->position->y);
    }
}
