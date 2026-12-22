<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPolygon\Character\FigureSkin;
use PHPolygon\Character\HumanoidRig;
use PHPolygon\Character\HumanoidSpec;
use PHPolygon\Component\HumanoidWalker;
use PHPolygon\Component\IdleLook;
use PHPolygon\Component\NavMeshAgent;
use PHPolygon\Component\SkinnedMeshRenderer;
use PHPolygon\Component\SkinnedPartPoses;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\Scene\SceneBuilder;
use PHPolygon\System\HumanoidSocialRigSystem;
use PHPolygon\System\HumanoidWalkSystem;
use PHPolygon\System\SkinnedPartPoseSystem;
use PHPUnit\Framework\TestCase;

final class SkinnedPartPosesTest extends TestCase
{
    /** @return array{0: World, 1: int} a walking figure that is ONE skinned entity (no part children) */
    private static function skinnedWalker(float $speed): array
    {
        $agent = new NavMeshAgent();
        $agent->currentVelocity = new Vec3($speed, 0.0, 0.0);
        $builder = new SceneBuilder();
        $builder->entity('S')
            ->with(new Transform3D(position: new Vec3(0.0, 0.4, 0.0)))
            ->with($agent)
            ->with(new HumanoidWalker())
            ->with(new SkinnedMeshRenderer('figure', 'mat'))
            ->with(new SkinnedPartPoses());
        $world = new World();

        return [$world, $builder->materialize($world)['S']];
    }

    private static function sink(World $world, int $id): SkinnedPartPoses
    {
        $sink = $world->getComponent($id, SkinnedPartPoses::class);
        self::assertInstanceOf(SkinnedPartPoses::class, $sink);

        return $sink;
    }

    public function testTheWalkSystemWritesTheLimbPosesIntoTheSinkOfASkinnedFigure(): void
    {
        [$world, $id] = self::skinnedWalker(1.5);
        (new HumanoidWalkSystem())->update($world, 0.1);

        $sink = self::sink($world, $id);
        self::assertArrayHasKey('Leg_0', $sink->parts);
        self::assertArrayHasKey('Foot_1', $sink->parts);
        self::assertTrue($sink->dirty);
    }

    public function testASkinnedFigureKeepsPartsFromEarlierFrames(): void
    {
        [$world, $id] = self::skinnedWalker(1.5);
        $sink = self::sink($world, $id);
        $sink->parts['Head'] = [new Vec3(0.0, 1.6, 0.0), Quaternion::fromEuler(0.0, 0.3, 0.0)];
        (new HumanoidWalkSystem())->update($world, 0.1);

        self::assertArrayHasKey('Head', $sink->parts);
        self::assertArrayHasKey('Leg_0', $sink->parts);
    }

    public function testTheSocialRigTurnsTheHeadOfASkinnedFigureInTheSink(): void
    {
        [$world, $id] = self::skinnedWalker(0.0);
        $look = new IdleLook(1);
        $look->headYaw = 0.5;
        $world->attachComponent($id, $look);
        (new HumanoidSocialRigSystem())->update($world, 0.1);

        $sink = self::sink($world, $id);
        self::assertArrayHasKey('Head', $sink->parts);
        self::assertGreaterThan(0.01, abs($sink->parts['Head'][1]->y));
    }

    public function testThePaletteSystemTurnsTheSinkIntoABonePaletteOnlyWhenItChanged(): void
    {
        $spec = new HumanoidSpec();
        [$world, $id] = self::skinnedWalker(1.5);
        $palettes = new SkinnedPartPoseSystem($spec, FigureSkin::forSpec($spec), HumanoidRig::forSpec($spec));
        $renderer = $world->getComponent($id, SkinnedMeshRenderer::class);
        self::assertInstanceOf(SkinnedMeshRenderer::class, $renderer);

        (new HumanoidWalkSystem())->update($world, 0.1);
        $palettes->update($world, 0.1);
        $first = $renderer->palette();
        self::assertNotNull($first);
        self::assertFalse(self::sink($world, $id)->dirty);

        (new HumanoidWalkSystem())->update($world, 0.1);
        $palettes->update($world, 0.1);
        self::assertNotSame($first, $renderer->palette(), 'a later stride gives another palette');
    }
}
