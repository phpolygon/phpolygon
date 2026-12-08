<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPolygon\Character\HumanoidGait;
use PHPolygon\Character\HumanoidSpec;
use PHPolygon\Component\HumanoidWalker;
use PHPolygon\Component\NameTag;
use PHPolygon\Component\NavMeshAgent;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\Entity;
use PHPolygon\ECS\World;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\Scene\SceneBuilder;
use PHPolygon\System\HumanoidWalkSystem;
use PHPUnit\Framework\TestCase;

final class HumanoidWalkSystemTest extends TestCase
{
    /** @return array{0: World, 1: array<string, int>} */
    private static function figure(float $speed): array
    {
        $builder = new SceneBuilder();
        $agent = new NavMeshAgent();
        $agent->currentVelocity = new Vec3($speed, 0.0, 0.0);
        $root = $builder->entity('W')->with(new Transform3D(position: new Vec3(0.0, 0.4, 0.0)))->with($agent)->with(new HumanoidWalker());
        foreach ((new HumanoidGait(new HumanoidSpec()))->pose(0.0, 0.0) as $name => [$pos, $rot]) {
            $root->child("W_{$name}")->with(new Transform3D(position: $pos, rotation: $rot));
        }
        $root->child('W_Shadow')->with(new Transform3D());
        $world = new World();

        return [$world, $builder->materialize($world)];
    }

    public function testRestPoseStandsOnTheSolePlaneAndTheStrideMovesTheLegsApart(): void
    {
        $gait = new HumanoidGait(new HumanoidSpec());
        $rest = $gait->pose(0.0, 0.0);
        // Foot centre half a shoe height above the sole plane.
        self::assertEqualsWithDelta(0.044, $rest['Foot_0'][0]->y, 1e-9);

        $stride = $gait->pose(M_PI / 2.0, 1.0);
        self::assertGreaterThan(0.2, abs($stride['Foot_0'][0]->z - $stride['Foot_1'][0]->z));
    }

    public function testAMovingFigureTurnsAdvancesAndStandsOnTheFloor(): void
    {
        [$world, $map] = self::figure(1.5);
        $system = new HumanoidWalkSystem(ground: static fn (float $x, float $z, float $maxY): float => 0.0, groundPartLift: 0.02);
        $system->update($world, 0.1);

        $walker = $world->getComponent($map['W'], HumanoidWalker::class);
        self::assertEqualsWithDelta(0.39, $walker->phase, 1e-9);
        $root = $world->getComponent($map['W'], Transform3D::class);
        self::assertEqualsWithDelta(1.0, abs($root->rotation->dot(Quaternion::fromEuler(0.0, M_PI / 2.0, 0.0))), 1e-9);
        self::assertEqualsWithDelta(0.0, $root->position->y, 0.15);
        // The ground part stays at its lift above the floor despite the bob.
        $shadow = $world->getComponent($map['W_Shadow'], Transform3D::class);
        self::assertEqualsWithDelta(0.02, $root->position->y + $shadow->position->y, 1e-9);
        self::assertSame('W_Leg_0', $world->getComponent($map['W_Leg_0'], NameTag::class)->name);
    }

    public function testAFrozenFigureIsLeftAlone(): void
    {
        [$world, $map] = self::figure(1.5);
        $system = new class extends HumanoidWalkSystem {
            protected function isFrozen(World $world, Entity $entity): bool
            {
                return true;
            }
        };
        $system->update($world, 0.1);

        self::assertSame(0.0, $world->getComponent($map['W'], HumanoidWalker::class)->phase);
        self::assertSame(0.4, $world->getComponent($map['W'], Transform3D::class)->position->y);
    }
}
