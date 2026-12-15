<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPolygon\Character\HumanoidKit;
use PHPolygon\Character\HumanoidLayout;
use PHPolygon\Component\HumanoidHaul;
use PHPolygon\Component\HumanoidWalker;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\NavMeshAgent;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Command\DrawMeshInstanced;
use PHPolygon\Rendering\NullRenderer3D;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Scene\SceneBuilder;
use PHPolygon\System\HumanoidWalkSystem;
use PHPolygon\System\Renderer3DSystem;
use PHPolygon\System\Transform3DSystem;
use PHPUnit\Framework\TestCase;

/** Hauling figures made of part entities still draw as one instanced draw per part, with the hauled pose. */
final class HumanoidHaulDrawTest extends TestCase
{
    public function testTwoHaulingFiguresShareOneDrawPerPartAndCarryTheirPose(): void
    {
        $layout = new HumanoidLayout(new HumanoidKit());
        $builder = new SceneBuilder();
        foreach (['A' => 0.0, 'B' => 3.0] as $figure => $x) {
            $root = $builder->entity($figure)->with(new Transform3D(position: new Vec3($x, 0.0, 0.0)))
                ->with(new NavMeshAgent())->with(new HumanoidWalker())->with(HumanoidHaul::push(0.5, 0.95, 0.38));
            foreach ($layout->geometry() as $part) {
                // One material per part name, so a draw is identified by mesh + material.
                $root->child("{$figure}_{$part->name}")
                    ->with(new Transform3D(position: $part->position, rotation: $part->rotation))
                    ->with(new MeshRenderer(meshId: $part->meshId, materialId: "mat_{$part->name}", batchable: true));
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
        $world->addSystem(new HumanoidWalkSystem());
        $world->addSystem(new Transform3DSystem());
        $world->addSystem(new Renderer3DSystem($spy, new RenderCommandList()));

        // Several frames: the engine keeps resting and moved instances apart, settle first.
        for ($frame = 0; $frame < 3; $frame++) {
            $world->update(1.0 / 60.0);
            $world->render();
        }

        $byMaterial = [];
        foreach ($spy->instanced as $draw) {
            self::assertArrayNotHasKey($draw->materialId, $byMaterial, "{$draw->materialId} drawn twice");
            $byMaterial[$draw->materialId] = $draw;
        }
        foreach (['Torso', 'Head', 'Deltoid_0', 'Arm_1', 'Hand_0', 'Hand_1', 'Foot_0'] as $part) {
            self::assertArrayHasKey("mat_{$part}", $byMaterial, $part);
            $matrices = $byMaterial["mat_{$part}"]->matrices;
            self::assertCount(2, $matrices, $part);
            foreach (['A', 'B'] as $i => $figure) {
                $expected = $world->getComponent($map["{$figure}_{$part}"], Transform3D::class)->worldMatrix->getTranslation();
                self::assertLessThan(1e-9, $matrices[$i]->getTranslation()->sub($expected)->length(), "{$figure} {$part}");
            }
        }
        // And the drawn pose is the hauled one: the hand is on the grip, the torso leans.
        self::assertLessThan(1e-6, $byMaterial['mat_Hand_0']->matrices[1]->getTranslation()->sub(new Vec3(3.0 - 0.25, 0.95, 0.38))->length());
        self::assertGreaterThan(0.03, $byMaterial['mat_Torso']->matrices[0]->getTranslation()->z);
    }
}
