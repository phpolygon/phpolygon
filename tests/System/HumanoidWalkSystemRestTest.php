<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPolygon\Character\HumanoidGait;
use PHPolygon\Character\HumanoidSpec;
use PHPolygon\Component\HumanoidWalker;
use PHPolygon\Component\NavMeshAgent;
use PHPolygon\Component\SkinnedPartPoses;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\Scene\SceneBuilder;
use PHPolygon\System\HumanoidWalkSystem;
use PHPUnit\Framework\TestCase;

/**
 * A figure that stands still on a floor it already sampled is not put on the floor again. The oracle
 * runs the same seeded sequence of walking, stopping, being moved and turned from outside through a
 * resting system and one that always runs the whole step, and compares every transform and pose.
 */
final class HumanoidWalkSystemRestTest extends TestCase
{
    private const FIGURES = 6;

    /** False until a region streams in: there is no floor for x < -2 before. */
    private static bool $floorAppears = false;

    /** A floor with a slope and a kerb, a pure function of the position (and of $floorAppears). */
    private static function floor(float $x, float $z, float $maxY): ?float
    {
        if (!self::$floorAppears && $x < -2.0) {
            return null;
        }
        $y = 0.05 * $x + ($z > 3.0 ? 0.12 : 0.0);

        return $y <= $maxY ? $y : null;
    }

    /** @return array{World, list<int>, list<list<int>>, list<?SkinnedPartPoses>} root ids, part ids per figure, sinks */
    private function scene(): array
    {
        $builder = new SceneBuilder();
        $names = array_keys((new HumanoidGait(new HumanoidSpec()))->pose(0.0, 0.0));
        $rootNames = [];
        for ($i = 0; $i < self::FIGURES; $i++) {
            $agent = new NavMeshAgent();
            $agent->currentVelocity = new Vec3(0.0, 0.0, 0.0);
            $root = $builder->entity("F{$i}")
                ->with(new Transform3D(position: new Vec3($i * 2.0, 0.4, $i * 1.0), rotation: Quaternion::fromEuler(0.0, $i * 0.4, 0.0)))
                ->with($agent)
                ->with(new HumanoidWalker());
            if ($i % 2 === 1) {
                $root->with(new SkinnedPartPoses());
            }
            foreach ($names as $name) {
                $root->child("F{$i}_{$name}")->with(new Transform3D());
            }
            $root->child("F{$i}_Shadow")->with(new Transform3D());
            $rootNames[] = "F{$i}";
        }
        $world = new World();
        $map = $builder->materialize($world);
        $roots = [];
        $parts = [];
        $sinks = [];
        foreach ($rootNames as $i => $name) {
            $roots[] = $map[$name];
            $ids = [];
            foreach ([...$names, 'Shadow'] as $part) {
                $ids[] = $map["{$name}_{$part}"];
            }
            $parts[] = $ids;
            $sinks[] = $world->tryGetComponent($map[$name], SkinnedPartPoses::class);
        }

        return [$world, $roots, $parts, $sinks];
    }

    public function testRestedRunEqualsAnAlwaysRunSystemOverASeededSequence(): void
    {
        [$wa, $rootsA, $partsA, $sinksA] = $this->scene();
        [$wb, $rootsB, $partsB, $sinksB] = $this->scene();
        $a = new HumanoidWalkSystem(ground: self::floor(...), groundPartLift: 0.02);
        $b = new HumanoidWalkSystem(ground: self::floor(...), groundPartLift: 0.02);
        $b->rest = false;

        mt_srand(77);
        $restFrames = 0;
        self::$floorAppears = false;
        for ($frame = 0; $frame < 400; $frame++) {
            self::$floorAppears = $frame >= 200;
            foreach ([[$wa, $rootsA], [$wb, $rootsB]] as $k => [$world, $roots]) {
                mt_srand(1000 + $frame); // the same draws for both worlds
                foreach ($roots as $i => $id) {
                    $roll = mt_rand(0, 99);
                    $agent = $world->getComponent($id, NavMeshAgent::class);
                    $root = $world->getComponent($id, Transform3D::class);
                    if ($roll < 6) {
                        $agent->currentVelocity = new Vec3(mt_rand(-20, 20) / 10.0, 0.0, mt_rand(-20, 20) / 10.0);
                    } elseif ($roll < 14) {
                        $agent->currentVelocity = new Vec3(0.0, 0.0, 0.0);
                    } elseif ($roll < 16) {
                        $root->position = new Vec3(mt_rand(-50, 50) / 10.0, $root->position->y, mt_rand(-50, 50) / 10.0);
                    } elseif ($roll < 18) {
                        $root->rotation = Quaternion::fromEuler(0.0, mt_rand(0, 600) / 100.0, 0.0);
                    }
                    // Moving figures drift their root, like a path would.
                    $v = $agent->currentVelocity;
                    if ($v->x !== 0.0 || $v->z !== 0.0) {
                        $root->position = new Vec3($root->position->x + $v->x * 0.016, $root->position->y, $root->position->z + $v->z * 0.016);
                    }
                }
                ($k === 0 ? $a : $b)->update($world, 0.016);
            }

            foreach ($rootsA as $i => $idA) {
                $idB = $rootsB[$i];
                $ra = $wa->getComponent($idA, Transform3D::class);
                $rb = $wb->getComponent($idB, Transform3D::class);
                self::assertSame($rb->position->toArray(), $ra->position->toArray(), "root position $i, frame $frame");
                self::assertSame($rb->rotation->toArray(), $ra->rotation->toArray(), "root rotation $i, frame $frame");
                foreach ($partsA[$i] as $j => $partA) {
                    $ta = $wa->getComponent($partA, Transform3D::class);
                    $tb = $wb->getComponent($partsB[$i][$j], Transform3D::class);
                    self::assertSame($tb->position->toArray(), $ta->position->toArray(), "part $j position of $i, frame $frame");
                    self::assertSame($tb->rotation->toArray(), $ta->rotation->toArray(), "part $j rotation of $i, frame $frame");
                }
                $wA = $wa->getComponent($idA, \PHPolygon\Component\HumanoidWalker::class);
                $wB = $wb->getComponent($idB, \PHPolygon\Component\HumanoidWalker::class);
                self::assertSame($wB->phase, $wA->phase);
                self::assertSame($wB->amplitude, $wA->amplitude);
                if ($sinksA[$i] !== null && $sinksB[$i] !== null) {
                    self::assertSame($sinksB[$i]->cacheKey, $sinksA[$i]->cacheKey, "cache key $i, frame $frame");
                    self::assertSame(array_keys($sinksB[$i]->parts), array_keys($sinksA[$i]->parts));
                }
            }
            $restFrames += $this->countResting($a);
        }
        self::assertGreaterThan(300, $restFrames, 'the sequence stands still often enough to test the rest');
    }

    public function testAFootWithoutAFloorIsProbedAgainAndFindsItWhenItAppears(): void
    {
        // One foot stands over a region without a floor; it appears later. A figure that rested on the other
        // foot's sample alone would never react.
        $available = false;
        $ground = static function (float $x, float $z, float $maxY) use (&$available): ?float {
            // The region that streams in lies higher than the rest.
            return $x > 0.02 ? ($available ? 0.3 : null) : 0.1;
        };
        $worlds = [];
        $systems = [];
        $roots = [];
        foreach ([true, false] as $rest) {
            [$world, $ids] = $this->scene();
            $system = new HumanoidWalkSystem(ground: $ground, groundPartLift: 0.02);
            $system->rest = $rest;
            $worlds[] = $world;
            $systems[] = $system;
            $roots[] = $ids[0];
        }
        for ($frame = 0; $frame < 60; $frame++) {
            $available = $frame >= 30;
            foreach ($worlds as $k => $world) {
                $systems[$k]->update($world, 0.016);
            }
            $a = $worlds[0]->getComponent($roots[0], Transform3D::class)->position;
            $b = $worlds[1]->getComponent($roots[1], Transform3D::class)->position;
            self::assertSame($b->toArray(), $a->toArray(), "root position, frame $frame");
        }
    }

    private function countResting(HumanoidWalkSystem $system): int
    {
        $n = 0;
        $state = (new \ReflectionProperty(HumanoidWalkSystem::class, 'state'))->getValue($system);
        foreach ($state as $footing) {
            if ($footing->rest !== null) {
                $n++;
            }
        }

        return $n;
    }
}
