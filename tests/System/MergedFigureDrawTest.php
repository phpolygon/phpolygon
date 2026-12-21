<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPolygon\Character\FigurePart;
use PHPolygon\Character\HumanoidKit;
use PHPolygon\Character\HumanoidLayout;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Command\DrawMeshInstanced;
use PHPolygon\Rendering\NullRenderer3D;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Scene\SceneBuilder;
use PHPolygon\System\Renderer3DSystem;
use PHPolygon\System\Transform3DSystem;
use PHPUnit\Framework\TestCase;

/** A merged figure is a few entities per figure, and figures of one look still share one instanced draw per mesh. */
final class MergedFigureDrawTest extends TestCase
{
    protected function tearDown(): void
    {
        MeshRegistry::clear();
    }

    public function testMergedFiguresDrawOneInstancedBatchPerGroup(): void
    {
        MeshRegistry::clear();
        $kit = new HumanoidKit();
        foreach ($kit->ids() as $n => $id) {
            MeshRegistry::register($id, BoxMesh::generate(0.1 + 0.01 * $n, 0.2, 0.3));
        }
        $materials = [FigurePart::SKIN => 'm_skin', FigurePart::CHEST => 'm_cloth', FigurePart::SHIRT => 'm_cloth', FigurePart::PANTS => 'm_cloth', FigurePart::SHOE => 'm_shoe', FigurePart::HAIR => 'm_hair'];
        $layout = new HumanoidLayout($kit);
        $flatParts = count($layout->parts($materials));
        $figure = $layout->merged($materials)->register();

        $builder = new SceneBuilder();
        $figures = 5;
        for ($i = 0; $i < $figures; $i++) {
            $root = $builder->entity("F{$i}")->with(new Transform3D(position: new Vec3($i * 2.0, 0.0, 0.0)));
            foreach ($figure->groups as $g => $group) {
                $root->child("F{$i}_G{$g}")->with(new Transform3D())
                    ->with(new MeshRenderer(meshId: $group->meshId, materialId: $group->materialId, castShadows: $group->castShadows, batchable: true));
            }
        }
        $world = new World();
        $map = $builder->materialize($world);

        $spy = new class extends NullRenderer3D {
            /** @var list<DrawMeshInstanced> */
            public array $instanced = [];

            public function render(RenderCommandList $commandList): void
            {
                $this->instanced = $commandList->ofType(DrawMeshInstanced::class);
            }
        };
        $world->addSystem(new Transform3DSystem());
        $world->addSystem(new Renderer3DSystem($spy, new RenderCommandList()));
        for ($frame = 0; $frame < 3; $frame++) {
            $world->update(1.0 / 60.0);
            $world->render();
        }

        self::assertCount(count($figure->groups) * $figures + $figures, $map, 'entities: roots and one per group');
        self::assertLessThan($flatParts, count($figure->groups));
        self::assertCount(count($figure->groups), $spy->instanced);
        foreach ($spy->instanced as $draw) {
            self::assertCount($figures, $draw->matrices, $draw->materialId);
        }
    }
}
