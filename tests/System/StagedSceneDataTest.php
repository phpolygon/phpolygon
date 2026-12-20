<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\StagedDemonstration;
use PHPolygon\Component\StagedMover;
use PHPolygon\Component\StagedPart;
use PHPolygon\Component\StagedSignal;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\Serializer\AttributeSerializer;
use PHPolygon\ECS\World;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\Scene\PrefabRegistry;
use PHPolygon\Scene\Scene;
use PHPolygon\Scene\SceneBuilder;
use PHPolygon\Scene\Transpiler\JsonSceneLoader;
use PHPolygon\Scene\Transpiler\PhpCodeGenerator;
use PHPolygon\System\StagedSceneSystem;
use PHPUnit\Framework\TestCase;

/** The staged components as data: scene builder, scene JSON and generated PHP. */
final class StagedSceneDataTest extends TestCase
{
    /** @return list<object> */
    private function components(): array
    {
        return [
            new StagedPart('a', false, ['a', 'b'], 2, true, 'hall', 0.5, 2.0, false, false, 'drv', '3'),
            new StagedMover(
                'a',
                new Vec3(1.0, 2.0, 3.0),
                new Vec3(4.0, 5.0, 6.0),
                Quaternion::identity(),
                Quaternion::fromAxisAngle(new Vec3(0.0, 1.0, 0.0), 1.0),
                0.25,
                2.0,
                [StagedMover::waypoint(1.0, new Vec3(2.0, 3.0, 4.0))],
                true,
                1.5,
                0.5,
                'drv',
                'arm',
            ),
            new StagedDemonstration('a', new Vec3(7.0, 0.0, 8.0), 4.0),
            new StagedSignal('a', 'belt', 7),
        ];
    }

    public function testEveryPropertySurvivesTheJsonRoundTrip(): void
    {
        $serializer = new AttributeSerializer();
        foreach ($this->components() as $component) {
            $json = json_encode($serializer->toArray($component), JSON_THROW_ON_ERROR);
            /** @var array<string, mixed> $data */
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            $copy = $serializer->fromArray($data, $component::class);

            self::assertEquals($serializer->toArray($component), $serializer->toArray($copy));
            self::assertEquals($component, $copy);
        }
    }

    public function testASceneFileMayLeaveOutAnyKey(): void
    {
        $serializer = new AttributeSerializer();
        foreach ([StagedPart::class, StagedMover::class, StagedDemonstration::class, StagedSignal::class] as $class) {
            $component = $serializer->fromArray(['_class' => $class], $class);

            self::assertEquals(new $class(), $component, $class);
        }
    }

    public function testJsonScenesDriveTheSystem(): void
    {
        $builder = new SceneBuilder();
        (new JsonSceneLoader())->load($builder, ['entities' => [
            ['name' => 'Lamp', 'components' => [
                ['_class' => MeshRenderer::class, 'meshId' => 'box', 'materialId' => 'm', 'visible' => false],
                ['_class' => StagedPart::class, 'key' => 'a', 'onAt' => 1],
            ]],
            ['name' => 'Lift', 'components' => [
                ['_class' => Transform3D::class, 'position' => ['x' => 0, 'y' => 0, 'z' => 0], 'rotation' => ['x' => 0, 'y' => 0, 'z' => 0, 'w' => 1], 'scale' => ['x' => 1, 'y' => 1, 'z' => 1]],
                ['_class' => StagedMover::class, 'key' => 'a', 'end' => ['x' => 0, 'y' => 4, 'z' => 0], 'duration' => 2, 'waypoints' => [[1, 0, 1, 0]]],
            ]],
        ]], new PrefabRegistry());
        $world = new World();
        $ids = $builder->materialize($world);

        $reached = false;
        $system = new StagedSceneSystem(function () use (&$reached): bool {
            return $reached;
        });
        $system->update($world, 0.1);
        $reached = true;
        $system->completed('a');
        $system->update($world, 0.1); // time 0
        $system->update($world, 1.0);

        $lamp = $world->getComponent($ids['Lamp'], MeshRenderer::class);
        $lift = $world->getComponent($ids['Lift'], Transform3D::class);
        self::assertTrue($lamp->visible);
        self::assertEqualsWithDelta(1.0, $lift->position->y, 1e-9, 'at the way point');
        $system->update($world, 0.5);
        self::assertEqualsWithDelta(2.5, $lift->position->y, 1e-9, 'half way from the way point to the end');
    }

    public function testGeneratedSceneCodeRebuildsTheComponents(): void
    {
        $serializer = new AttributeSerializer();
        $entities = [];
        foreach ($this->components() as $i => $component) {
            /** @var array<string, mixed> $data */
            $data = json_decode(json_encode($serializer->toArray($component), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
            $entities[] = ['name' => "E{$i}", 'components' => [$data]];
        }
        // The signal source is an entity reference, so the document has to hold that entity.
        $entities[0]['id'] = 7;
        $class = 'StagedGenerated' . bin2hex(random_bytes(4));
        $code = (new PhpCodeGenerator())->generate(['name' => 'staged', '_scene' => "PHPolygon\\Tests\\Generated\\{$class}", 'entities' => $entities]);
        eval(substr($code, strlen('<?php')));
        /** @var class-string<Scene> $fqcn */
        $fqcn = "PHPolygon\\Tests\\Generated\\{$class}";
        $builder = new SceneBuilder();
        (new $fqcn())->build($builder);
        $world = new World();
        $ids = $builder->materialize($world);

        self::assertSame([], $builder->unresolvedReferences());

        foreach ($this->components() as $i => $component) {
            $expected = $serializer->toArray($component);
            if (($expected['source'] ?? null) === 7) {
                $expected['source'] = $ids['E0'];
            }
            // The generator prints floats with PHP's `precision`, so the last digits may differ.
            self::assertEqualsWithDelta(
                $expected,
                $serializer->toArray($world->getComponent($ids["E{$i}"], $component::class)),
                1e-9,
                $code,
            );
        }
    }
}
