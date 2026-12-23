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

    /** @return array{0: World, 1: list<int>} two skinned walkers whose stride phases differ by less than one cache step */
    private static function twoWalkers(): array
    {
        $builder = new SceneBuilder();
        foreach (['A', 'B'] as $name) {
            $agent = new NavMeshAgent();
            $agent->currentVelocity = new Vec3(1.2, 0.0, 0.0);
            $builder->entity($name)
                ->with(new Transform3D(position: new Vec3(0.0, 0.4, 0.0)))
                ->with($agent)
                ->with(new HumanoidWalker())
                ->with(new SkinnedMeshRenderer('figure', 'mat'))
                ->with(new SkinnedPartPoses());
        }
        $world = new World();
        $ids = $builder->materialize($world);

        return [$world, [$ids['A'], $ids['B']]];
    }

    public function testFiguresInTheSameStrideStepShareOnePalette(): void
    {
        $spec = new HumanoidSpec();
        [$world, [$a, $b]] = self::twoWalkers();
        $world->getComponent($a, HumanoidWalker::class)->phase = 1.001;
        $world->getComponent($b, HumanoidWalker::class)->phase = 1.003;
        $palettes = new SkinnedPartPoseSystem($spec, FigureSkin::forSpec($spec), HumanoidRig::forSpec($spec));

        (new HumanoidWalkSystem())->update($world, 0.0001);
        $palettes->update($world, 0.0001);

        $first = $world->getComponent($a, SkinnedMeshRenderer::class)->palette();
        self::assertNotNull($first);
        self::assertSame($first, $world->getComponent($b, SkinnedMeshRenderer::class)->palette());
        self::assertSame(1, $palettes->builds(), 'the second figure took the cached palette');
    }

    public function testAHaulingFigureIsNeverServedFromTheCache(): void
    {
        $spec = new HumanoidSpec();
        [$world, [$a]] = self::twoWalkers();
        $world->attachComponent($a, \PHPolygon\Component\HumanoidHaul::carry(new Vec3(0.3, 0.3, 0.3), new Vec3(0.0, 1.0, 0.3)));
        $palettes = new SkinnedPartPoseSystem($spec, FigureSkin::forSpec($spec), HumanoidRig::forSpec($spec));

        (new HumanoidWalkSystem())->update($world, 0.1);
        self::assertNull(self::sink($world, $a)->cacheKey);
        $palettes->update($world, 0.1);
        $before = $palettes->builds();
        (new HumanoidWalkSystem())->update($world, 0.1);
        $palettes->update($world, 0.1);
        self::assertGreaterThan($before, $palettes->builds());
    }

    public function testASocialPoseDropsTheCacheKey(): void
    {
        [$world, [$a]] = self::twoWalkers();
        (new HumanoidWalkSystem())->update($world, 0.1);
        self::assertNotNull(self::sink($world, $a)->cacheKey);
        $look = new IdleLook(1);
        $look->headYaw = 0.4;
        $world->attachComponent($a, $look);
        (new HumanoidSocialRigSystem())->update($world, 0.1);
        self::assertNull(self::sink($world, $a)->cacheKey);
    }

    public function testAStandingHaulerDoesNotRebuildAnUnchangedPalette(): void
    {
        $spec = new HumanoidSpec();
        [$world, [$a, $b]] = self::twoWalkers();
        $world->getComponent($a, NavMeshAgent::class)->currentVelocity = new Vec3(0.0, 0.0, 0.0);
        $world->getComponent($b, NavMeshAgent::class)->currentVelocity = new Vec3(0.0, 0.0, 0.0);
        $world->attachComponent($a, \PHPolygon\Component\HumanoidHaul::carry(new Vec3(0.3, 0.3, 0.3), new Vec3(0.0, 1.0, 0.3)));
        $walk = new HumanoidWalkSystem(ground: static fn (float $x, float $z, float $maxY): float => 0.0, groundPartLift: 0.02);
        $palettes = new SkinnedPartPoseSystem($spec, FigureSkin::forSpec($spec), HumanoidRig::forSpec($spec));

        $walk->update($world, 0.1);
        $palettes->update($world, 0.1);
        $built = $palettes->builds();
        self::assertGreaterThan(0, $built);

        $walk->update($world, 0.1);
        $palettes->update($world, 0.1);
        self::assertSame($built, $palettes->builds(), 'the same pose again is no new palette');
    }
}
