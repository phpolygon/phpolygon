<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Streaming;

use PHPUnit\Framework\TestCase;
use PHPolygon\Streaming\CellStreamer;
use PHPolygon\Streaming\CellStreamerConfig;
use PHPolygon\Streaming\FrameBudget;
use PHPolygon\Streaming\UnitStreamer;
use PHPolygon\Tests\Streaming\Jobs\CellBakeJob;
use PHPolygon\Tests\Thread\Jobs\StreamingTestJobs;
use PHPolygon\Thread\AsyncJobPool;
use PHPolygon\Thread\ParallelCapability;

/**
 * The block-level streamer next to the cell streamer: a second job kind on the same pool.
 */
class UnitStreamerTest extends TestCase
{
    /** @var list<AsyncJobPool> */
    private array $pools = [];

    protected function tearDown(): void
    {
        foreach ($this->pools as $p) {
            $p->shutdown();
        }
        $this->pools = [];
    }

    private function pool(int $workers = 0, int $perCollect = PHP_INT_MAX): AsyncJobPool
    {
        $pool = new AsyncJobPool($workers, '512M', 30.0, 2, $perCollect);
        $pool->register('unit', StreamingTestJobs::class . '::echo');
        $pool->register('flaky', StreamingTestJobs::class . '::fail');
        $pool->register('bake', CellBakeJob::class . '::bake');

        return $this->pools[] = $pool;
    }

    /**
     * @return array{0: UnitStreamer, 1: \stdClass}
     */
    private function rig(?AsyncJobPool $pool = null, string $handler = 'unit', int $inFlight = 8, int $perFrame = 8, ?\Closure $accept = null, ?\Closure $apply = null, ?FrameBudget $budget = null, int $deny = 5): array
    {
        $log = new \stdClass();
        $log->requests = [];
        $log->applies = [];
        $log->evictions = [];
        $s = new UnitStreamer(
            $pool ?? $this->pool(),
            $handler,
            static function (string $key, int $variant, int $epoch) use ($log): array {
                $log->requests[] = [$key, $variant, $epoch];

                return ['unit' => $key, 'variant' => $variant, 'epoch' => $epoch];
            },
            $apply !== null ? $apply($log) : static function (string $key, int $variant, mixed $value) use ($log): void {
                $log->applies[] = [$key, $variant, $value['epoch']];
            },
            static function (string $key) use ($log): void {
                $log->evictions[] = $key;
            },
            $accept,
            null,
            $inFlight,
            $perFrame,
            $deny,
            $budget,
        );

        return [$s, $log];
    }

    private function settle(UnitStreamer $s, int $max = 60): int
    {
        for ($i = 1; $i <= $max; $i++) {
            $s->update();
            if ($s->isSettled()) {
                return $i;
            }
        }
        $this->fail('not settled');
    }

    public function testWantedUnitsAreBuiltOnceNearestFirst(): void
    {
        [$s, $log] = $this->rig();
        $s->setWanted(['far' => 30.0, 'near' => 1.0, 'mid' => 10.0]);

        $this->settle($s);

        $this->assertSame(['near', 'mid', 'far'], array_column($log->requests, 0));
        $this->assertSame(['near', 'mid', 'far'], array_column($log->applies, 0));
        $this->assertSame(3, $s->counters['applied']);
        $s->update();
        $this->assertCount(3, $log->requests, 'nothing is asked for twice');
    }

    public function testInFlightAndResultsPerFrameAreCapped(): void
    {
        [$s, $log] = $this->rig(null, 'unit', 2, 1);
        $s->setWanted(array_combine(array_map(static fn (int $i): string => "u{$i}", range(0, 5)), range(0, 5)));

        $u = $s->update();
        $this->assertSame(2, $u['submitted']);
        $this->assertSame(2, $s->inFlight());
        $u = $s->update();
        $this->assertSame(1, $u['applied'], 'one result per frame');
        $this->assertLessThanOrEqual(2, $s->inFlight());

        $this->settle($s);
        $this->assertCount(6, $log->applies);
    }

    public function testAVariantChangeReplacesTheResidentUnit(): void
    {
        [$s, $log] = $this->rig();
        $s->setWanted(['a' => [1.0, 3]]);
        $this->settle($s);
        $this->assertSame(['a' => 3], $s->residentUnits());

        $s->setWanted(['a' => [1.0, 2]]);
        $this->assertFalse($s->isSettled());
        $this->settle($s);

        $this->assertSame(['a' => 2], $s->residentUnits());
        $this->assertSame(1, $s->counters['relod']);
        $this->assertSame([], $log->evictions, 'replaced in place, not evicted');
    }

    public function testUnitsOutsideWantedAndKeptAreReleased(): void
    {
        [$s, $log] = $this->rig();
        $s->setWanted(['a' => 1, 'b' => 2, 'c' => 3]);
        $this->settle($s);

        $s->setWanted(['a' => 1], ['b']);
        $u = $s->update();

        $this->assertSame(1, $u['evicted']);
        $this->assertSame(['c'], $log->evictions);
        $this->assertTrue($s->isResident('b'), 'kept by the hysteresis');
        $this->assertFalse($s->isResident('c'));
    }

    public function testResultOfAUnitThatFellOutBeforeItArrivedIsDropped(): void
    {
        $pool = $this->pool(0, 0);   // nothing runs yet
        [$s, $log] = $this->rig($pool);
        $s->setWanted(['a' => 1]);
        $s->update();
        $this->assertSame(1, $s->inFlight());

        $s->setWanted([]);
        $s->update();

        $this->assertSame(0, $s->inFlight(), 'the job was cancelled');
        $this->assertSame([], $log->applies);
    }

    public function testAcceptVetoesAResultWhoseOwnerIsGone(): void
    {
        $gone = false;
        [$s, $log] = $this->rig(null, 'unit', 8, 8, static function (string $key) use (&$gone): bool {
            return !$gone;
        });
        $s->setWanted(['a' => 1]);
        $s->update();           // submitted, the inline pool runs it on the next collect
        $gone = true;
        $s->update();

        $this->assertSame([], $log->applies);
        $this->assertSame(1, $s->counters['stale']);
    }

    public function testAFailedUnitIsLeftAloneForDenyFramesThenTriedAgain(): void
    {
        $pool = $this->pool();
        [$s, $log] = $this->rig($pool, 'flaky', 8, 8, null, null, null, 4);
        $s->setWanted(['bad' => 1]);

        $s->update();   // submit
        $s->update();   // fails
        $this->assertSame(1, $s->counters['failed']);
        $requests = count($log->requests);
        for ($i = 0; $i < 3; $i++) {
            $s->update();
        }
        $this->assertCount($requests, $log->requests, 'denied');
        $this->assertTrue($s->isSettled(), 'a denied unit does not hold the settle gate');
        for ($i = 0; $i < 3; $i++) {
            $s->update();
        }
        $this->assertGreaterThan($requests, count($log->requests), 'asked for again after the denial');
    }

    public function testDenyOnDemand(): void
    {
        [$s, $log] = $this->rig();
        $s->deny('a', 3);
        $s->setWanted(['a' => 1]);
        $s->update();
        $this->assertSame([], $log->requests);
        for ($i = 0; $i < 6; $i++) {
            $s->update();
        }
        $this->assertSame(['a'], array_column($log->applies, 0));
    }

    public function testForgetDropsAUnitWithoutCallingEvictAndItIsBuiltAgain(): void
    {
        [$s, $log] = $this->rig();
        $s->setWanted(['a' => 1]);
        $this->settle($s);

        $this->assertTrue($s->forget('a'));
        $this->assertFalse($s->forget('a'));
        $this->assertSame([], $log->evictions);
        $this->settle($s);

        $this->assertCount(2, $log->requests);
        $this->assertTrue($s->isResident('a'));
    }

    public function testInvalidateRaisesTheEpochAndNeverInstallsAnOlderResult(): void
    {
        $pool = $this->pool(0, 0);
        [$s, $log] = $this->rig($pool);
        $s->setWanted(['a' => 1]);
        $s->update();
        $this->assertSame(1, $s->inFlight());

        $s->invalidate();
        $this->assertSame(2, $s->epoch());
        $this->assertSame(0, $s->inFlight());
        $this->assertSame(2, $pool->epochFloor('unit'));
        $this->assertSame(PHP_INT_MIN, $pool->epochFloor('bake'), 'the cell lane is untouched');
    }

    public function testInvalidateKeepsResidentContentUntilReplaced(): void
    {
        [$s, $log] = $this->rig();
        $s->setWanted(['a' => 1]);
        $this->settle($s);
        $log->applies = [];

        $s->invalidate();
        $this->assertTrue($s->isResident('a'));
        $this->assertFalse($s->isSettled());
        $this->settle($s);

        $this->assertSame([['a', 0, 2]], $log->applies);
        $this->assertSame([], $log->evictions);
    }

    public function testAnotherStreamerOnTheSamePoolKeepsItsResults(): void
    {
        $pool = $this->pool();
        $cellLog = new \stdClass();
        $cellLog->applied = [];
        $cells = new CellStreamer(
            new CellStreamerConfig(cellSize: 100.0, loadRadius: 1, unloadRadius: 2, prefetchRadius: 0, frameBudgetMs: 1000.0),
            $pool,
            'bake',
            static fn (int $cx, int $cz, int $lod, int $epoch): array => [$cx, $cz, $lod, $epoch],
            static function (int $cx, int $cz, int $lod, mixed $value, int $epoch) use ($cellLog): void {
                $cellLog->applied[] = CellStreamer::key($cx, $cz);
            },
            static function (int $cx, int $cz): void {
            },
        );
        $budget = new FrameBudget(1000.0, 100_000_000);
        [$units, $log] = $this->rig($pool, 'unit', 8, 8, null, null, $budget);
        $units->setWanted(['5:5#0.0' => 1, '5:5#1.0' => 2]);

        for ($i = 0; $i < 10; $i++) {
            $budget->begin();
            $cells->update(550.0, 550.0);
            $units->update();
            $units->setWanted(['5:5#0.0' => 1, '5:5#1.0' => 2]);
        }

        $this->assertCount(9, $cellLog->applied, 'every cell result reached the cell streamer');
        $this->assertSame(['5:5#0.0', '5:5#1.0'], array_column($log->applies, 0), 'and every unit result the unit streamer');
        $this->assertSame(0, $units->counters['stale']);
        $this->assertSame(0, $cells->stats()->droppedTotal);
    }

    public function testSteppedInstallsFinishOverFramesAndAnEvictedHalfIsRolledBack(): void
    {
        $steps = 0;
        $apply = static function (\stdClass $log) use (&$steps): \Closure {
            return static function (string $key, int $variant, mixed $value) use ($log, &$steps): \Generator {
                try {
                    for ($i = 0; $i < 3; $i++) {
                        $steps++;
                        yield;
                    }
                    $log->applies[] = [$key, $variant, $value['epoch']];
                } finally {
                    $log->finally[] = $key;
                }
            };
        };
        $clock = 0;
        $budget = new FrameBudget(1000.0, 1_000_000, static function () use (&$clock): int {
            return $clock += 1_000_000_000;   // every look at the clock is a second: the budget is always spent after one step
        });
        [$s, $log] = $this->rig(null, 'unit', 8, 8, null, $apply, $budget);
        $log->finally = [];
        $s->setWanted(['a' => 1, 'b' => 2]);

        $budget->begin();
        $s->update();   // submit both
        $frames = 0;
        while (count($log->applies) < 2 && $frames++ < 40) {
            $budget->begin();
            $s->update();
        }
        $this->assertCount(2, $log->applies);
        $this->assertSame(6, $steps);
        $this->assertGreaterThan(3, $frames, 'spread over several frames');

        // Half-installed unit that falls out of the wanted set.
        $s->setWanted(['c' => 1]);
        $budget->begin();
        $s->update();   // evicts a, b; submits c
        $budget->begin();
        $s->update();   // c arrives, one step
        $this->assertFalse($s->isResident('c'));
        $s->setWanted([]);
        $budget->begin();
        $s->update();

        $this->assertContains('c', $log->evictions, 'the half-installed unit is rolled back through evict');
        $this->assertContains('c', $log->finally);
    }

    public function testWithRealWorkersBothKindsOfJobCompleteOnOnePool(): void
    {
        if (!ParallelCapability::isAvailable()) {
            $this->markTestSkipped('ext-parallel (ZTS) not available');
        }
        $pool = $this->pool(2);
        $cellsDone = [];
        $cells = new CellStreamer(
            new CellStreamerConfig(cellSize: 100.0, loadRadius: 1, unloadRadius: 2, prefetchRadius: 0, frameBudgetMs: 1000.0),
            $pool,
            'bake',
            static fn (int $cx, int $cz, int $lod, int $epoch): array => [$cx, $cz, $lod, $epoch],
            static function (int $cx, int $cz, int $lod, mixed $value, int $epoch) use (&$cellsDone): void {
                $cellsDone[CellStreamer::key($cx, $cz)] = strlen((string) $value);
            },
            static function (int $cx, int $cz): void {
            },
        );
        [$units, $log] = $this->rig($pool);
        $wanted = [];
        for ($i = 0; $i < 12; $i++) {
            $wanted["u{$i}"] = $i;
        }
        $units->setWanted($wanted);

        $deadline = hrtime(true) + 20_000_000_000;
        while ((!$cells->isSettled() || !$units->isSettled()) && hrtime(true) < $deadline) {
            $cells->update(550.0, 550.0);
            $units->update();
        }

        $this->assertTrue($cells->isSettled());
        $this->assertTrue($units->isSettled());
        $this->assertCount(9, $cellsDone);
        $this->assertCount(12, $log->applies);
        foreach ($log->applies as [$key, $variant, $epoch]) {
            $this->assertSame(1, $epoch);
        }
    }
}
