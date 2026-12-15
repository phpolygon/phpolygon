<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPolygon\Character\HumanoidKit;
use PHPolygon\Character\HumanoidLayout;
use PHPolygon\Character\HumanoidSpec;
use PHPolygon\Component\HumanoidHaul;
use PHPolygon\Component\HumanoidWalker;
use PHPolygon\Component\NavMeshAgent;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\Serializer\AttributeSerializer;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;
use PHPolygon\Scene\SceneBuilder;
use PHPolygon\System\HumanoidWalkSystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Hauling while walking: in every frame the drawn hands (root transform times part transform) are on the grips, and
 * the legs do exactly what they do without a haul.
 */
final class HumanoidHaulWalkTest extends TestCase
{
    private const float DT = 1.0 / 60.0;

    private const array LEGS = ['Leg_0', 'Leg_1', 'Shin_0', 'Shin_1', 'Foot_0', 'Foot_1'];

    /** @return array{0: World, 1: array<string, int>} a figure made of one entity per layout part, plus load and pack */
    private static function figure(?HumanoidHaul $haul): array
    {
        $builder = new SceneBuilder();
        $root = $builder->entity('W')->with(new Transform3D(position: new Vec3(2.0, 0.0, -1.0)))
            ->with(new NavMeshAgent())->with(new HumanoidWalker());
        if ($haul !== null) {
            $root->with($haul);
        }
        foreach ((new HumanoidLayout(new HumanoidKit(new HumanoidSpec())))->geometry() as $part) {
            $root->child("W_{$part->name}")->with(new Transform3D(position: $part->position, rotation: $part->rotation));
        }
        $root->child('W_Load')->with(new Transform3D(position: new Vec3(0.0, 0.3, 0.7)));
        $root->child('W_Pack')->with(new Transform3D(position: new Vec3(0.0, 1.15, -0.2)));
        $world = new World();

        return [$world, $builder->materialize($world)];
    }

    /** Move along (0.6, 0.8) at $speed for one frame and run the system. */
    private static function step(World $world, int $rootId, HumanoidWalkSystem $system, float $speed): void
    {
        $velocity = new Vec3(0.6 * $speed, 0.0, 0.8 * $speed);
        $world->getComponent($rootId, NavMeshAgent::class)->currentVelocity = $velocity;
        $root = $world->getComponent($rootId, Transform3D::class);
        $root->position = $root->position->add($velocity->mul(self::DT));
        $system->update($world, self::DT);
    }

    /** @param array<string, int> $map */
    private static function drawn(World $world, array $map, string $part): Vec3
    {
        $root = $world->getComponent($map['W'], Transform3D::class);

        return $root->position->add($root->rotation->rotateVec3($world->getComponent($map["W_{$part}"], Transform3D::class)->position));
    }

    private static function onFigure(World $world, int $rootId, Vec3 $local): Vec3
    {
        $root = $world->getComponent($rootId, Transform3D::class);

        return $root->position->add($root->rotation->rotateVec3($local));
    }

    /** @return iterable<string, array{0: HumanoidHaul, 1: bool, 2: bool}> haul, planted feet, ground sampler */
    public static function hauls(): iterable
    {
        yield 'push, planted' => [HumanoidHaul::push(0.5, 0.95, 0.38), true, true];
        yield 'pull, planted' => [HumanoidHaul::pull(0.44, 0.85, 0.28), true, true];
        yield 'carry, planted' => [HumanoidHaul::carry(new Vec3(0.4, 0.3, 0.3), new Vec3(0.0, 1.05, 0.32)), true, true];
        yield 'push, stick gait' => [HumanoidHaul::push(0.5, 0.95, 0.38), false, true];
        yield 'carry, no ground' => [HumanoidHaul::carry(new Vec3(0.4, 0.3, 0.3), new Vec3(0.0, 1.05, 0.32)), true, false];
    }

    #[DataProvider('hauls')]
    public function testHandsStayOnTheGripsAndTheLegsWalkAsBefore(HumanoidHaul $haul, bool $planted, bool $grounded): void
    {
        $ground = $grounded ? static fn (float $x, float $z, float $maxY): float => 0.0 : null;
        [$world, $map] = self::figure($haul);
        [$plainWorld, $plainMap] = self::figure(null);
        $system = new HumanoidWalkSystem(ground: $ground, plantedFeet: $planted);
        $plainSystem = new HumanoidWalkSystem(ground: $ground, plantedFeet: $planted);
        $swing = 0.0;
        $lastFoot = null;

        for ($frame = 0; $frame < 240; $frame++) {
            $speed = $frame < 180 ? 1.3 : 0.0; // walk, then stand with the load
            self::step($world, $map['W'], $system, $speed);
            self::step($plainWorld, $plainMap['W'], $plainSystem, $speed);

            $root = $world->getComponent($map['W'], Transform3D::class);
            foreach ([[0, $haul->rightGrip], [1, $haul->leftGrip]] as [$i, $grip]) {
                $expected = self::onFigure($world, $map['W'], $grip);
                if ($haul->groundRelative) {
                    $expected = new Vec3($expected->x, $grip->y, $expected->z); // the floor is at 0: constant height
                }
                self::assertLessThan(1e-6, self::drawn($world, $map, "Hand_{$i}")->sub($expected)->length(), "frame {$frame}: hand {$i} off its grip (m)");
            }
            foreach (self::LEGS as $name) {
                self::assertEquals($plainWorld->getComponent($plainMap["W_{$name}"], Transform3D::class)->position, $world->getComponent($map["W_{$name}"], Transform3D::class)->position, "frame {$frame}: {$name}");
                self::assertEquals($plainWorld->getComponent($plainMap["W_{$name}"], Transform3D::class)->rotation, $world->getComponent($map["W_{$name}"], Transform3D::class)->rotation, "frame {$frame}: {$name}");
            }
            self::assertEquals($plainWorld->getComponent($plainMap['W'], Transform3D::class)->position, $root->position);
            // The load hangs level with the grips when it rolls on the ground.
            $load = self::drawn($world, $map, 'Load');
            self::assertEqualsWithDelta($haul->groundRelative ? 0.3 : $root->position->y + 0.3, $load->y, 1e-9);

            $foot = self::drawn($world, $map, 'Foot_0');
            if ($lastFoot !== null) {
                $swing = max($swing, $foot->sub($lastFoot)->length());
            }
            $lastFoot = $foot;
        }
        self::assertGreaterThan(0.01, $swing, 'the figure did not walk');
    }

    public function testAStandingFigureTakesHoldWithoutAGroundSamplerAndLetsGoAgain(): void
    {
        [$world, $map] = self::figure(null);
        $system = new HumanoidWalkSystem(extraUpperBodyParts: ['Pack']);
        $before = [];
        foreach ($map as $name => $id) {
            $t = $world->getComponent($id, Transform3D::class);
            $before[$name] = [$t->position, $t->rotation];
        }

        $haul = new HumanoidHaul(new Vec3(-0.25, 0.95, 0.38), new Vec3(0.25, 0.95, 0.38), lean: 0.3);
        $world->attachComponent($map['W'], $haul);
        $system->update($world, self::DT);
        self::assertLessThan(1e-6, self::drawn($world, $map, 'Hand_0')->sub(self::onFigure($world, $map['W'], $haul->rightGrip))->length());
        foreach (['Torso', 'Head', 'Pack'] as $name) {
            self::assertGreaterThan($before["W_{$name}"][0]->z + 0.04, $world->getComponent($map["W_{$name}"], Transform3D::class)->position->z, "{$name} leans");
        }
        $leaned = $world->getComponent($map['W_Pack'], Transform3D::class)->position;
        $system->setGround(null); // forgets the figure's footing, not its rest poses
        $system->update($world, self::DT);
        self::assertTrue($leaned->equals($world->getComponent($map['W_Pack'], Transform3D::class)->position, 1e-12), 'lean must not add up');

        $haul->weight = 0.0;
        $system->update($world, self::DT);
        foreach ($before as $name => [$pos, $rot]) {
            $t = $world->getComponent($map[$name], Transform3D::class);
            self::assertLessThan(1e-9, $t->position->sub($pos)->length(), "{$name} back to rest");
            self::assertEqualsWithDelta(1.0, abs($t->rotation->dot($rot)), 1e-9, "{$name} back to rest");
        }
    }

    public function testWeightEasesTheArmsAndKeepsThemConnected(): void
    {
        [$world, $map] = self::figure(HumanoidHaul::push(0.5, 0.95, 0.38));
        $haul = $world->getComponent($map['W'], HumanoidHaul::class); // the builder clones components
        $haul->weight = 0.5;
        (new HumanoidWalkSystem())->update($world, self::DT);
        $body = (new HumanoidSpec())->body;
        foreach ([0, 1] as $i) {
            $arm = $world->getComponent($map["W_Arm_{$i}"], Transform3D::class);
            $fore = $world->getComponent($map["W_Forearm_{$i}"], Transform3D::class);
            $elbow = $arm->position->add($arm->rotation->rotateVec3(new Vec3(0.0, -$body->upperArmLength, 0.0)));
            self::assertLessThan(1e-9, $elbow->sub($fore->position)->length());
            $hand = self::drawn($world, $map, "Hand_{$i}");
            self::assertGreaterThan(0.05, $hand->sub(self::onFigure($world, $map['W'], $i === 0 ? $haul->rightGrip : $haul->leftGrip))->length());
        }
    }

    public function testTheComponentSurvivesSerialisation(): void
    {
        $haul = new HumanoidHaul(new Vec3(-1.0, 2.0, 3.0), new Vec3(1.0, 2.0, 3.0), 0.4, true, false, 0.5, new Vec3(0.1, -1.0, 0.0));
        $serializer = new AttributeSerializer();
        $copy = $serializer->fromArray($serializer->toArray($haul), HumanoidHaul::class);

        self::assertEquals($haul, $copy);
    }
}
