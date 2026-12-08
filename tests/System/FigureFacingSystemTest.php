<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPolygon\Character\FigureStance;
use PHPolygon\Character\HumanoidKit;
use PHPolygon\Character\HumanoidLayout;
use PHPolygon\Component\Camera3DComponent;
use PHPolygon\Component\FigureFacing;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Geometry\MeshData;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Vec3;
use PHPolygon\Scene\SceneBuilder;
use PHPolygon\System\FigureFacingSystem;
use PHPUnit\Framework\TestCase;

final class FigureFacingSystemTest extends TestCase
{
    protected function setUp(): void
    {
        MeshRegistry::clear();
        $triangle = new MeshData([0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 1.0, 0.0], [0.0, 0.0, 1.0, 0.0, 0.0, 1.0, 0.0, 0.0, 1.0], [0.0, 0.0, 1.0, 0.0, 0.0, 1.0], [0, 1, 2]);
        foreach ((new HumanoidKit())->ids() as $id) {
            MeshRegistry::register($id, $triangle);
        }
    }

    protected function tearDown(): void
    {
        MeshRegistry::clear();
    }

    public function testTheAddressedFigureTurnsToTheViewerAndBackToItsBuiltPose(): void
    {
        $stance = new FigureStance(new HumanoidLayout(new HumanoidKit()));
        $anchor = new Vec3(0.0, 0.0, 0.0);
        $builder = new SceneBuilder();
        $builder->entity('npc')->with(new Transform3D())->with(new FigureFacing(baseYaw: M_PI, anchor: $anchor, entityPrefix: 'npc'));
        foreach ($stance->standingTransforms($anchor, M_PI) as $name => [$pos, $rot, $scale]) {
            $builder->entity("npc_{$name}")->with(new Transform3D(position: $pos, rotation: $rot, scale: $scale));
        }
        // The viewer stands at +X: facing it is yaw -pi/2.
        $builder->entity('viewer')->with(new Transform3D(position: new Vec3(3.0, 0.0, 0.0)))->with(new Camera3DComponent());
        $world = new World();
        $map = $builder->materialize($world);
        $world->getComponent($map['viewer'], Transform3D::class)->worldMatrix = $world->getComponent($map['viewer'], Transform3D::class)->getLocalMatrix();

        $active = new \stdClass();
        $active->id = $map['npc'];
        $system = new class($stance, static fn (): ?int => $active->id, Camera3DComponent::class) extends FigureFacingSystem {
            /** @var list<string> */
            public array $log = [];
            public int $posedParts = 0;

            protected function onWake(World $world, int $id, FigureFacing $facing): void
            {
                $this->log[] = 'wake';
            }

            protected function onSleep(World $world, int $id, FigureFacing $facing): void
            {
                $this->log[] = 'sleep';
            }

            protected function onPosed(World $world, int $id, FigureFacing $facing, array $parts): void
            {
                $this->posedParts = count($parts);
            }
        };

        $facing = $world->getComponent($map['npc'], FigureFacing::class);
        $torso = $world->getComponent($map['npc_Torso'], Transform3D::class);
        $built = clone $torso->rotation;

        $system->update($world, 0.05);
        // The head leads the body.
        self::assertGreaterThan(abs($facing->yaw - M_PI), abs($facing->headYaw - M_PI));
        for ($i = 0; $i < 120; $i++) {
            $system->update($world, 0.05);
        }
        self::assertEqualsWithDelta(1.0, abs($torso->rotation->dot(FigureStance::bodyRotation(-M_PI / 2.0))), 1e-6);
        self::assertSame(26, $system->posedParts);

        $active->id = null;
        for ($i = 0; $i < 120; $i++) {
            $system->update($world, 0.05);
        }
        self::assertTrue($system->isIdle());
        self::assertSame(['wake', 'sleep'], $system->log);
        self::assertSame(M_PI, $facing->yaw);
        self::assertSame($built->toArray(), $torso->rotation->toArray());
    }
}
