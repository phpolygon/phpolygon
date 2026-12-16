<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPolygon\Component\Grazer;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\Serializer\AttributeSerializer;
use PHPolygon\ECS\World;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\Scene\Layout\Zone;
use PHPolygon\System\HerdSystem;
use PHPUnit\Framework\TestCase;

final class HerdSystemTest extends TestCase
{
    private const float DT = 1.0 / 20.0;

    /** @var list<array{0: Grazer, 1: Transform3D}> */
    private array $animals = [];

    private function herd(int $count, HerdSystem $system, float $radius = 8.0): World
    {
        $world = new World();
        $world->addSystem($system);
        $this->animals = [];
        for ($i = 0; $i < $count; $i++) {
            $transform = new Transform3D(new Vec3(($i % 4) * 2.0 - 3.0, 0.0, intdiv($i, 4) * 2.0 - 3.0));
            $grazer = new Grazer();
            $grazer->herd = 'sheep';
            $grazer->home = Vec3::zero();
            $grazer->radius = $radius;
            $grazer->seed = $i + 1;
            $grazer->grazeMin = 1.0;
            $grazer->grazeMax = 4.0;
            $world->createEntity()->attach($transform)->attach($grazer);
            $this->animals[] = [$grazer, $transform];
        }

        return $world;
    }

    private function elapse(World $world, float $seconds, ?\Closure $check = null): void
    {
        for ($i = (int) round($seconds / self::DT); $i > 0; $i--) {
            $world->update(self::DT);
            if ($check !== null) {
                $check();
            }
        }
    }

    public function testAnimalsGrazeAndWalkAndStayInThePastureWithTheirDistance(): void
    {
        $world = $this->herd(8, new HerdSystem());
        $states = [];
        $moved = array_fill(0, 8, 0.0);
        $last = array_map(static fn (array $a): Vec3 => $a[1]->position, $this->animals);
        $this->elapse($world, 120.0, function () use (&$states, &$moved, &$last): void {
            foreach ($this->animals as $i => [$grazer, $transform]) {
                $states[$grazer->state] = true;
                $p = $transform->position;
                $moved[$i] += sqrt(($p->x - $last[$i]->x) ** 2 + ($p->z - $last[$i]->z) ** 2);
                $last[$i] = $p;
                self::assertLessThanOrEqual(8.0 + 1e-6, sqrt($p->x ** 2 + $p->z ** 2), 'inside the pasture');
                foreach ($this->animals as $j => [, $other]) {
                    if ($j > $i) {
                        $q = $other->position;
                        self::assertGreaterThan(1.0, sqrt(($p->x - $q->x) ** 2 + ($p->z - $q->z) ** 2), 'they keep their distance');
                    }
                }
            }
        });
        self::assertSame([Grazer::GRAZING => true, Grazer::WALKING => true], $states);
        foreach ($moved as $distance) {
            self::assertGreaterThan(2.0, $distance, 'every animal walks now and then');
        }
    }

    public function testNobodyWalksIntoAKeepOutZone(): void
    {
        $pond = Zone::around('pond', new Vec3(3.5, 0.0, 3.5), new Vec3(2.0, 5.0, 2.0));
        $world = $this->herd(6, new HerdSystem(keepOut: [$pond]));
        $this->elapse($world, 90.0, function () use ($pond): void {
            foreach ($this->animals as [, $transform]) {
                self::assertFalse($pond->containsXZ($transform->position));
            }
        });
    }

    public function testTheyFleeFromAThreatAndSettleAgain(): void
    {
        $threats = [];
        $world = $this->herd(1, new HerdSystem(threats: function () use (&$threats): array {
            return $threats;
        }), radius: 20.0);
        [$grazer, $transform] = $this->animals[0];
        $grazer->fleeRadius = 6.0;
        $this->elapse($world, 0.5);
        $threats = [new Vec3($transform->position->x + 2.0, 0.0, $transform->position->z)];
        $before = $transform->position;
        $this->elapse($world, 3.0);
        self::assertSame(Grazer::FLEEING, $grazer->state);
        self::assertLessThan($before->x - 1.0, $transform->position->x, 'away from the threat');
        $threats = [];
        $this->elapse($world, 20.0);
        self::assertNotSame(Grazer::FLEEING, $grazer->state);
    }

    public function testTheSameSeedsWalkTheSameWayAndTheGroundSetsTheHeight(): void
    {
        $run = function (): array {
            $world = $this->herd(4, new HerdSystem(ground: static fn (float $x, float $z): float => 0.1 * $x));
            $this->elapse($world, 40.0);

            return array_map(static fn (array $a): array => [$a[1]->position->x, $a[1]->position->y, $a[1]->position->z], $this->animals);
        };
        $first = $run();
        self::assertSame($first, $run());
        foreach ($first as [$x, $y]) {
            self::assertEqualsWithDelta(0.1 * $x, $y, 0.05);
        }
    }

    public function testAPlacedAnimalTurnsFromTheWayItFacesInsteadOfSnapping(): void
    {
        $world = $this->herd(1, new HerdSystem(), radius: 20.0);
        [$grazer, $transform] = $this->animals[0];
        $grazer->yawOffset = 0.3;
        $transform->rotation = Quaternion::fromEuler(0.0, 2.4, 0.0);
        $facing = static fn (): float => atan2(
            $transform->rotation->rotateVec3(new Vec3(0.0, 0.0, 1.0))->x,
            $transform->rotation->rotateVec3(new Vec3(0.0, 0.0, 1.0))->z,
        );
        $last = $facing();
        $walked = false;
        $this->elapse($world, 30.0, function () use (&$last, &$walked, $facing, $grazer): void {
            $now = $facing();
            self::assertLessThanOrEqual($grazer->turnRate * self::DT + 1e-6, abs(atan2(sin($now - $last), cos($now - $last))));
            $last = $now;
            $walked = $walked || $grazer->state === Grazer::WALKING;
        });
        self::assertTrue($walked);
    }

    public function testItSurvivesTheSerializer(): void
    {
        $grazer = new Grazer();
        $grazer->herd = 'goats';
        $grazer->home = new Vec3(1.0, 0.0, 2.0);
        $serializer = new AttributeSerializer();
        $back = $serializer->fromArray($serializer->toArray($grazer), Grazer::class);
        self::assertInstanceOf(Grazer::class, $back);
        self::assertSame('goats', $back->herd);
        self::assertSame(2.0, $back->home?->z);
        self::assertSame(Grazer::GRAZING, $back->state);
    }
}
