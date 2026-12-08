<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPolygon\Character\BodyDriverInterface;
use PHPolygon\Character\FigurePart;
use PHPolygon\Character\FirstPersonBodyBuilder;
use PHPolygon\Character\HumanoidKit;
use PHPolygon\Character\TorsoAttachment;
use PHPolygon\Component\CharacterController3D;
use PHPolygon\Component\FigureBodyPart;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\World;
use PHPolygon\Geometry\MeshData;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Vec3;
use PHPolygon\Scene\SceneBuilder;
use PHPolygon\System\FirstPersonBodySystem;
use PHPUnit\Framework\TestCase;

final class TestLook extends AbstractComponent implements BodyDriverInterface
{
    public float $yaw = 0.0;
    public float $pitch = 0.0;

    public function bodyYaw(): float
    {
        return $this->yaw;
    }

    public function bodyPitch(): float
    {
        return $this->pitch;
    }
}

final class FirstPersonBodySystemTest extends TestCase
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

    /** @return array{0: World, 1: array<string, int>} */
    private static function body(TestLook $look): array
    {
        $materials = [];
        foreach ([FigurePart::SHIRT, FigurePart::PANTS, FigurePart::SKIN, FigurePart::HAIR, FigurePart::SHOE, FigurePart::EYE_WHITE, FigurePart::PUPIL, FigurePart::GLINT, FigurePart::MOUTH] as $role) {
            $materials[$role] = "mat_{$role}";
        }
        $builder = new SceneBuilder();
        $controller = new CharacterController3D();
        $controller->isGrounded = true;
        $builder->entity('Player')->with(new Transform3D(position: new Vec3(0.0, 0.9, 0.0)))->with($look)->with($controller);
        (new FirstPersonBodyBuilder(
            new HumanoidKit(),
            $materials,
            attachments: [new TorsoAttachment('Pack', 'pack_mesh', 'pack_mat', new Vec3(0.0, 0.06, 0.165))],
        ))->build($builder);
        $world = new World();

        return [$world, $builder->materialize($world)];
    }

    public function testEntityOrderNamesAndMaterials(): void
    {
        [$world, $map] = self::body(new TestLook());
        $names = array_values(array_diff(array_keys($map), ['Player']));

        $expected = ['Torso', 'Pack', 'Hip', 'Neck', 'Head', 'Hair', 'Eyes', 'Pupils', 'Glints', 'Brows', 'Nose', 'Mouth'];
        foreach (['L', 'R'] as $s) {
            array_push($expected, "Deltoid_{$s}", "ArmUp_{$s}", "ArmLo_{$s}", "Hand_{$s}");
        }
        foreach (['L', 'R'] as $s) {
            array_push($expected, "ThighUp_{$s}", "Calf_{$s}", "Foot_{$s}");
        }
        self::assertSame(array_map(static fn (string $n): string => "PlayerBody_{$n}", $expected), $names);
        self::assertSame('char_hand_l', $world->getComponent($map['PlayerBody_Hand_L'], MeshRenderer::class)->meshId);
        self::assertSame('mat_shirt', $world->getComponent($map['PlayerBody_Torso'], MeshRenderer::class)->materialId);
        self::assertSame(0.0, $world->getComponent($map['PlayerBody_Head'], FigureBodyPart::class)->restYaw);
        self::assertSame(M_PI, $world->getComponent($map['PlayerBody_Hair'], FigureBodyPart::class)->restYaw);
    }

    public function testTheHeadHidesInFirstPersonAndShowsFromOutside(): void
    {
        [$world, $map] = self::body(new TestLook());
        $system = new FirstPersonBodySystem(TestLook::class);
        $head = $world->getComponent($map['PlayerBody_Head'], Transform3D::class);

        $system->update($world, 1.0 / 60.0);
        self::assertSame(0.0001, $head->scale->x);

        $system->showHiddenParts = true;
        $system->update($world, 1.0 / 60.0);
        self::assertSame(1.0, $head->scale->x);
        self::assertEqualsWithDelta(1.618, $head->position->y, 1e-9);
    }

    public function testStandingFeetRestOnTheSolePlaneAndTurnWithTheView(): void
    {
        [$world, $map] = self::body(new TestLook());
        $system = new FirstPersonBodySystem(TestLook::class);
        $system->showHiddenParts = true;
        $system->update($world, 1.0 / 60.0);

        $foot = $world->getComponent($map['PlayerBody_Foot_L'], Transform3D::class);
        self::assertEqualsWithDelta(0.044, $foot->position->y, 1e-9);
        self::assertEqualsWithDelta(-0.10, $foot->position->x, 1e-9);

        $world->getComponent($map['Player'], TestLook::class)->yaw = M_PI;
        $system->update($world, 1.0 / 60.0);
        self::assertEqualsWithDelta(0.10, $foot->position->x, 1e-9);
    }
}
