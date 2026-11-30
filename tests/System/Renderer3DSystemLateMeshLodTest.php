<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPUnit\Framework\TestCase;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\NullRenderer3D;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\System\Renderer3DSystem;
use PHPolygon\System\Transform3DSystem;

/**
 * An entity attached before its mesh is registered has an unbounded visibility entry. The screen-size
 * LOD of Renderer3DSystem must still drop it once the mesh is known and the entity is far and tiny,
 * as it did when the sphere was derived per entity every frame.
 */
final class Renderer3DSystemLateMeshLodTest extends TestCase
{
    protected function setUp(): void
    {
        MeshRegistry::clear();
        MaterialRegistry::clear();
    }

    protected function tearDown(): void
    {
        MeshRegistry::clear();
        MaterialRegistry::clear();
    }

    public function testATinyFarEntityWhoseMeshArrivedLateIsSizeCulled(): void
    {
        $world = new World();
        $transforms = new Transform3DSystem();
        $world->addSystem($transforms);
        foreach ([-400.0, -10.0] as $z) {
            $world->createEntity()
                ->attach(new Transform3D(new Vec3(0.0, 0.0, $z)))
                ->attach(new MeshRenderer('late_speck', 'm'));
        }
        $transforms->update($world, 0.016);
        MeshRegistry::register('late_speck', BoxMesh::generate(0.02, 0.02, 0.02));

        $spy = new class extends NullRenderer3D {
            /** @var list<object> */
            public array $commands = [];

            public function render(RenderCommandList $commandList): void
            {
                $this->commands = $commandList->getCommands();
            }
        };
        $list = new RenderCommandList();
        $list->add(new SetCamera(
            Mat4::lookAt(new Vec3(0.0, 0.0, 0.0), new Vec3(0.0, 0.0, -1.0), new Vec3(0.0, 1.0, 0.0)),
            Mat4::perspective(deg2rad(60.0), 1.0, 0.1, 500.0),
        ));
        (new Renderer3DSystem($spy, $list))->render($world);

        $draws = array_values(array_filter($spy->commands, static fn (object $c): bool => $c instanceof DrawMesh));
        self::assertCount(1, $draws, 'the near speck is drawn, the far one is below the screen-size ratio');
        self::assertEqualsWithDelta(-10.0, $draws[0]->modelMatrix->toArray()[14], 0.01);
    }
}
