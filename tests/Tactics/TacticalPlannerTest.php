<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Tactics;

use PHPolygon\Math\Rng;
use PHPolygon\Math\Vec3;
use PHPolygon\Navigation\NavGrid;
use PHPolygon\Tactics\SightBoxes;
use PHPolygon\Tactics\TacticalLimits;
use PHPolygon\Tactics\TacticalMember;
use PHPolygon\Tactics\TacticalPlanner;
use PHPolygon\Tactics\TacticalQuery;
use PHPolygon\Tactics\TacticalRole;
use PHPolygon\Tactics\TacticalSpot;
use PHPolygon\Thread\ParallelCapability;
use PHPUnit\Framework\TestCase;

class TacticalPlannerTest extends TestCase
{
    /** The threat stands at the origin, the squad comes from the north (+Z). */
    private NavGrid $grid;

    private SightBoxes $boxes;

    protected function setUp(): void
    {
        $this->grid = new NavGrid(-30.0, -30.0, 30.0, 30.0);
        $this->boxes = new SightBoxes();
        foreach ([[-9.0, 8.0], [0.0, 12.0], [9.0, 8.0], [-13.0, -2.0], [13.0, -2.0], [-6.0, -12.0], [6.0, -12.0], [0.0, 20.0]] as [$x, $z]) {
            $this->wall($x, $z, 3.0, 1.0);
        }
    }

    public function testCoverIsHiddenButCanPeekAtTheThreat(): void
    {
        $spots = $this->plan($this->query([TacticalRole::Cover, TacticalRole::Cover, TacticalRole::Cover]));

        $this->assertCount(3, $spots);
        foreach ($spots as $spot) {
            $this->assertSame(TacticalRole::Cover, $spot->role);
            $this->assertTrue($this->hidden($spot->position), 'hidden from the threat');
            $this->assertNotNull($spot->peek);
            $this->assertFalse($this->boxes->blocks($this->up($spot->peek), new Vec3(0.0, 1.6, 0.0)), 'the peek sees it');
            $this->assertTrue($this->grid->isWalkable($spot->position));
        }
        $this->assertApart($spots, 2.0);
    }

    public function testFlankersGoRoundTheSides(): void
    {
        $spots = $this->plan($this->query([TacticalRole::Flank, TacticalRole::Flank]));

        $this->assertCount(2, $spots);
        $sides = [];
        foreach ($spots as $spot) {
            // Angle between the way to the squad (+Z) and the way to the spot.
            $angle = rad2deg(acos($spot->position->z / hypot($spot->position->x, $spot->position->z)));
            $this->assertGreaterThanOrEqual(60.0, $angle);
            $sides[] = $spot->position->x <=> 0.0;
        }
        sort($sides);
        $this->assertSame([-1, 1], $sides, 'one on each side');
    }

    public function testAmbushSpotsKeepTheLimitsOfTheGame(): void
    {
        $limits = new TacticalLimits(minDistance: 11.0, excluded: [[-30.0, -30.0, 30.0, -1.0]], hidden: true);
        $observers = [new Vec3(0.0, 1.6, 0.0), new Vec3(2.0, 1.6, -1.0)];
        for ($seed = 1; $seed <= 8; $seed++) {
            $spots = $this->plan($this->query(
                [TacticalRole::Ambush, TacticalRole::Ambush],
                limits: $limits,
                observers: $observers,
                seed: $seed,
            ));
            $this->assertNotSame([], $spots, "seed {$seed}");
            foreach ($spots as $spot) {
                foreach ($observers as $eye) {
                    $this->assertGreaterThanOrEqual(11.0, hypot($spot->position->x - $eye->x, $spot->position->z - $eye->z));
                }
                $this->assertGreaterThanOrEqual(-1.0, $spot->position->z, 'never in the excluded zone');
                $this->assertTrue($limits->permits($spot->position, $observers, $this->boxes), 'never in sight');
                $this->assertNotNull($spot->peek);
                foreach ($observers as $eye) {
                    $this->assertGreaterThanOrEqual(11.0, hypot($spot->peek->x - $eye->x, $spot->peek->z - $eye->z), 'nor the peek');
                }
                $this->assertGreaterThanOrEqual(-1.0, $spot->peek->z, 'nor the peek in the excluded zone');
            }
        }
    }

    public function testNoPeekLeadsIntoAForbiddenZone(): void
    {
        $candidate = new Vec3(10.0, 0.0, 10.0);
        $free = $this->plan($this->query([TacticalRole::Cover], candidates: [$candidate], sample: false))['m0']->peek;
        $this->assertNotNull($free);
        $zone = [$free->x - 0.01, $free->z - 0.01, $free->x + 0.01, $free->z + 0.01];

        $spots = $this->plan($this->query(
            [TacticalRole::Cover],
            limits: new TacticalLimits(excluded: [$zone]),
            candidates: [$candidate],
            sample: false,
        ));

        $this->assertNotEquals($free, ($spots['m0'] ?? null)?->peek);
    }

    public function testAmbushesArePlannedFreelyAndFollowTheSeed(): void
    {
        $limits = new TacticalLimits(minDistance: 6.0, hidden: true);
        $plans = [];
        foreach (range(1, 6) as $seed) {
            $query = $this->query([TacticalRole::Ambush], limits: $limits, seed: $seed);
            $first = $this->plan($query);
            $this->assertEquals($first, $this->plan($query), 'same seed, same plan');
            $plans[] = serialize($first);
        }
        $this->assertGreaterThan(1, count(array_unique($plans)), 'other seeds choose other places');
    }

    public function testAuthoredSpotsAreUsedWhenSamplingIsOff(): void
    {
        $query = $this->query([TacticalRole::Cover], candidates: [new Vec3(10.0, 0.0, 10.0), new Vec3(5.0, 0.0, 5.0)], sample: false);

        $spots = $this->plan($query);

        $this->assertEquals(new Vec3(10.0, 0.0, 10.0), $spots['m0']->position);
    }

    public function testMembersWithoutARoleAreDividedUp(): void
    {
        $query = $this->query([null, null, null, null], flankShare: 0.25, ambushShare: 0.25);

        $roles = array_map(static fn(TacticalSpot $s): TacticalRole => $s->role, $this->plan($query));

        $count = array_count_values(array_map(static fn(TacticalRole $r): string => $r->value, $roles));
        $this->assertSame(['ambush' => 1, 'cover' => 2, 'flank' => 1], $this->sorted($count));
    }

    public function testSearchersSpreadOutAroundTheLastKnownPosition(): void
    {
        $spots = $this->plan($this->query([TacticalRole::Search, TacticalRole::Search, TacticalRole::Search]));

        $this->assertCount(3, $spots);
        foreach ($spots as $spot) {
            $this->assertLessThanOrEqual(14.0, hypot($spot->position->x, $spot->position->z));
        }
        $this->assertApart($spots, 4.0);
    }

    public function testAMemberWithoutASuitableSpotGetsNone(): void
    {
        $this->boxes = new SightBoxes();

        $this->assertSame([], $this->plan($this->query([TacticalRole::Cover])));
    }

    public function testASpotThatCannotBeReachedIsNotChosen(): void
    {
        // The squad is walled off from the western half.
        $this->grid->blockArea(-4.0, -30.0, -3.0, 30.0);

        $spots = $this->plan($this->query([TacticalRole::Flank, TacticalRole::Flank]));

        $this->assertNotSame([], $spots);
        foreach ($spots as $spot) {
            $this->assertGreaterThan(-3.0, $spot->position->x);
        }
    }

    public function testAnAnswerArrivesAFixedNumberOfTicksLater(): void
    {
        $query = $this->query([TacticalRole::Cover]);
        $planner = new TacticalPlanner($this->grid, $this->boxes, delayTicks: 3, workers: 0);

        $planner->request('squad', $query);
        $this->assertSame([], $planner->tick());
        $this->assertTrue($planner->isPending('squad'));
        $this->assertSame([], $planner->tick());
        $answers = $planner->tick();

        $this->assertEquals($this->plan($query), $answers['squad']);
        $this->assertFalse($planner->isPending('squad'));
    }

    public function testACancelledRequestIsNeverAnswered(): void
    {
        $planner = new TacticalPlanner($this->grid, $this->boxes, delayTicks: 2, workers: 0);
        $planner->request('a', $this->query([TacticalRole::Cover]));
        $planner->tick();
        $planner->cancel('a');

        $this->assertSame([], $planner->tick());
        $this->assertFalse($planner->isPending('a'));
    }

    public function testWorkersGiveTheSameAnswersInTheSameTicks(): void
    {
        if (!ParallelCapability::isAvailable()) {
            $this->markTestSkipped('ext-parallel is needed.');
        }
        $run = function (int $workers): array {
            $this->setUp();
            $planner = new TacticalPlanner($this->grid, $this->boxes, delayTicks: 2, workers: $workers);
            $planner->start();
            $rng = new Rng(9);
            $log = [];
            for ($tick = 0; $tick < 12; $tick++) {
                if ($tick === 6) {
                    // The level changes: the workers have to get the new copies.
                    $this->wall(-6.0, 6.0, 2.0, 2.0);
                    $this->grid->blockArea(-7.0, 5.0, -5.0, 7.0);
                }
                for ($squad = 0; $squad < 3; $squad++) {
                    if (!$planner->isPending("s{$squad}")) {
                        $planner->request("s{$squad}", $this->query(
                            [TacticalRole::Cover, TacticalRole::Flank, TacticalRole::Ambush],
                            seed: $rng->int(1, 1000),
                        ));
                    }
                }
                $log[] = $planner->tick();
                $planner->flush();
            }
            $this->assertSame($workers > 0, $planner->isThreaded());
            $this->assertSame(0, $planner->stats()['fallbacks']);
            $planner->shutdown();

            return $log;
        };

        $inline = $run(0);
        $this->assertNotSame([], array_merge(...array_map('array_values', $inline)));
        $this->assertEquals($inline, $run(1));
        $this->assertEquals($inline, $run(3));
    }

    /**
     * @param list<TacticalRole|null> $roles
     * @param list<Vec3> $observers
     * @param list<Vec3> $candidates
     */
    private function query(
        array $roles,
        ?TacticalLimits $limits = null,
        array $observers = [],
        array $candidates = [],
        bool $sample = true,
        int $seed = 1,
        float $flankShare = 0.0,
        float $ambushShare = 0.0,
    ): TacticalQuery {
        $members = [];
        foreach ($roles as $i => $role) {
            $members[] = new TacticalMember("m{$i}", new Vec3($i * 1.5 - 2.0, 0.0, 24.0), $role);
        }

        return new TacticalQuery(
            members: $members,
            threats: [new Vec3(0.0, 0.0, 0.0)],
            seed: $seed,
            observers: $observers,
            candidates: $candidates,
            sample: $sample,
            limits: $limits ?? new TacticalLimits(),
            flankShare: $flankShare,
            ambushShare: $ambushShare,
        );
    }

    /** @return array<string, TacticalSpot> */
    private function plan(TacticalQuery $query): array
    {
        $planner = new TacticalPlanner($this->grid, $this->boxes, delayTicks: 1, workers: 0);
        $planner->request('p', $query);

        return $planner->tick()['p'];
    }

    private function wall(float $x, float $z, float $width, float $depth): void
    {
        $this->boxes->add(new Vec3($x - $width / 2, 0.0, $z - $depth / 2), new Vec3($x + $width / 2, 3.0, $z + $depth / 2));
        $this->grid->blockArea($x - $width / 2, $z - $depth / 2, $x + $width / 2, $z + $depth / 2);
    }

    private function up(Vec3 $p): Vec3
    {
        return new Vec3($p->x, $p->y + 1.6, $p->z);
    }

    private function hidden(Vec3 $spot): bool
    {
        return $this->boxes->blocks(new Vec3(0.0, 1.6, 0.0), $this->up($spot));
    }

    /** @param array<string, TacticalSpot> $spots */
    private function assertApart(array $spots, float $distance): void
    {
        $spots = array_values($spots);
        for ($i = 0; $i < count($spots); $i++) {
            for ($j = $i + 1; $j < count($spots); $j++) {
                $this->assertGreaterThanOrEqual($distance, sqrt($spots[$i]->position->distanceSquaredTo($spots[$j]->position)));
            }
        }
    }

    /**
     * @param array<string, int> $counts
     * @return array<string, int>
     */
    private function sorted(array $counts): array
    {
        ksort($counts);

        return $counts;
    }
}
