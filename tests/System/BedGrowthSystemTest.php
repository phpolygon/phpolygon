<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPolygon\Component\BedGrowth;
use PHPolygon\Component\FoliageInstances;
use PHPolygon\ECS\Serializer\AttributeSerializer;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;
use PHPolygon\System\BedGrowthSystem;
use PHPolygon\Vegetation\GrowthStage;
use PHPUnit\Framework\TestCase;

final class BedGrowthSystemTest extends TestCase
{
    private const float DT = 1.0 / 30.0;

    private World $world;
    private BedGrowth $bed;
    private FoliageInstances $plants;
    private bool $still = false;

    private function build(int $count = 40): void
    {
        $this->world = new World();
        $this->world->addSystem(new BedGrowthSystem(fn (): bool => $this->still));
        $this->plants = new FoliageInstances('tulip');
        for ($i = 0; $i < $count; $i++) {
            $this->plants->add(new Vec3($i * 0.2, 0.0, 0.0), stage: GrowthStage::Full);
        }
        $this->bed = new BedGrowth();
        $this->world->createEntity()->attach($this->plants)->attach($this->bed);
    }

    private function elapse(float $seconds): void
    {
        for ($i = (int) round($seconds / self::DT); $i > 0; $i--) {
            $this->world->update(self::DT);
        }
    }

    /** @return array<int, int> stage value => number of plants */
    private function stages(): array
    {
        $out = [];
        for ($i = 0; $i < $this->plants->count(); $i++) {
            $out[$this->plants->stage($i)->value] = ($out[$this->plants->stage($i)->value] ?? 0) + 1;
        }

        return $out;
    }

    public function testTheFirstUpdateTakesTheProgressAtOnceAndNoBedMeansBareGround(): void
    {
        $this->build();
        $this->elapse(self::DT);
        self::assertSame([GrowthStage::Bare->value => 40], $this->stages());
        $this->build();
        $this->bed->progress = 1.0;
        $this->elapse(self::DT);
        self::assertSame([GrowthStage::Bloom->value => 40], $this->stages(), 'a loaded save shows its state, without growing');
        self::assertSame([], $this->bed->popping);
    }

    public function testPlantsGrowOneAfterAnotherThroughTheStagesAndPop(): void
    {
        $this->build();
        $this->elapse(self::DT);
        $this->bed->progress = 1.0;
        $this->bed->rate = 0.2;
        $sawMixed = false;
        $sawPop = false;
        $previous = 0;
        for ($i = 0; $i < 200; $i++) {
            $this->world->update(self::DT);
            $sum = 0;
            for ($p = 0; $p < 40; $p++) {
                $sum += $this->plants->stage($p)->value;
            }
            self::assertGreaterThanOrEqual($previous, $sum, 'never steps back while growing');
            $previous = $sum;
            $sawMixed = $sawMixed || count($this->stages()) >= 2;
            $sawPop = $sawPop || $this->bed->popping !== [];
        }
        self::assertTrue($sawMixed, 'not all at once');
        self::assertTrue($sawPop);
        self::assertSame([GrowthStage::Bloom->value => 40], $this->stages());
        self::assertSame([], $this->bed->popping, 'every pop has finished');
    }

    public function testAStillBedWritesNothingAndProgressCanGoBack(): void
    {
        $this->build(10);
        $this->bed->progress = 0.5;
        $this->elapse(1.0);
        $version = $this->plants->version;
        $this->elapse(2.0);
        self::assertSame($version, $this->plants->version, 'a settled bed bumps no version');
        $this->bed->progress = 0.0;
        $this->elapse(10.0);
        self::assertSame([GrowthStage::Bare->value => 10], $this->stages());
    }

    public function testRemovingAPlantDuringAPopLeavesNoPlantSmall(): void
    {
        $this->build(8);
        $this->elapse(self::DT);
        $this->bed->progress = 1.0;
        $this->bed->rate = 0.0;
        $this->elapse(self::DT);
        self::assertNotSame([], $this->bed->popping);
        $this->plants->remove(0);
        $this->elapse(self::DT);
        self::assertSame([], $this->bed->popping);
        foreach ($this->plants->instances as $row) {
            self::assertSame(1.0, $row[6]);
        }
    }

    public function testReducedMotionShowsTheStageAtOnceWithoutAPop(): void
    {
        $this->build(12);
        $this->elapse(self::DT);
        $this->still = true;
        $this->bed->progress = 1.0;
        $this->elapse(self::DT);
        self::assertSame([GrowthStage::Bloom->value => 12], $this->stages());
        self::assertSame([], $this->bed->popping);
    }

    public function testTheLagsDependOnSeedAndThresholdsAreTheGames(): void
    {
        $a = new BedGrowth();
        $a->seed = 1;
        $b = new BedGrowth();
        $b->seed = 2;
        $pa = array_map(static fn (int $i): float => BedGrowthSystem::plantProgress($a, $i, 0.5), range(0, 9));
        $pb = array_map(static fn (int $i): float => BedGrowthSystem::plantProgress($b, $i, 0.5), range(0, 9));
        self::assertNotSame($pa, $pb);
        self::assertSame($pa, array_map(static fn (int $i): float => BedGrowthSystem::plantProgress($a, $i, 0.5), range(0, 9)));
        $a->bloomAt = 1.01;
        self::assertSame(GrowthStage::Full, BedGrowthSystem::stageFor($a, 1.0), 'a bed that never blooms');
    }

    public function testItSurvivesTheSerializer(): void
    {
        $bed = new BedGrowth();
        $bed->progress = 0.6;
        $bed->seed = 9;
        $serializer = new AttributeSerializer();
        $back = $serializer->fromArray($serializer->toArray($bed), BedGrowth::class);
        self::assertInstanceOf(BedGrowth::class, $back);
        self::assertSame(0.6, $back->progress);
        self::assertSame(9, $back->seed);
        self::assertSame(-1.0, $back->shown, 'run-time state starts over: the save shows at once');
    }
}
