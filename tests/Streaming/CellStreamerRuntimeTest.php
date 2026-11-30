<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Streaming;

use PHPUnit\Framework\TestCase;
use PHPolygon\Streaming\CellStreamer;
use PHPolygon\Streaming\CellStreamerConfig;
use PHPolygon\Streaming\FrameBudget;
use PHPolygon\Tests\Streaming\Jobs\CellBakeJob;
use PHPolygon\Thread\AsyncJobPool;

/**
 * Run-time control of the cell streamer: reconfigure, degrade, forget, per-cell invalidate, teleport, epoch floor,
 * stepped installs, shared budgets and lanes. Deterministic: inline pool, fake clock, recording game side.
 */
class CellStreamerRuntimeTest extends TestCase
{
    private function pool(int $perCollect = PHP_INT_MAX): AsyncJobPool
    {
        $pool = new AsyncJobPool(0, '512M', 30.0, 2, $perCollect);
        $pool->register('bake', CellBakeJob::class . '::bake');
        $pool->register('bake2', CellBakeJob::class . '::bake');

        return $pool;
    }

    private static function config(array $override = []): CellStreamerConfig
    {
        return new CellStreamerConfig(...array_merge([
            'cellSize' => 100.0,
            'loadRadius' => 2,
            'unloadRadius' => 3,
            'lodByRing' => [0],
            'prefetchRadius' => 0,
            'maxInFlight' => 40,
            'maxRequestsPerFrame' => 40,
            'uploadBudgetBytes' => 10_000_000,
            'frameBudgetMs' => 1000.0,
        ], $override));
    }

    /**
     * @param (\Closure(int, int, int, mixed, int): mixed)|null $apply
     * @return array{0: CellStreamer, 1: \stdClass}
     */
    private function rig(CellStreamerConfig $config, ?AsyncJobPool $pool = null, string $handler = 'bake', ?\Closure $apply = null, ?FrameBudget $budget = null): array
    {
        $log = new \stdClass();
        $log->clock = 0;
        $log->requests = [];
        $log->applies = [];
        $log->evictions = [];
        $log->frame = 0;
        $s = new CellStreamer(
            $config,
            $pool ?? $this->pool(),
            $handler,
            static function (int $cx, int $cz, int $lod, int $epoch) use ($log): array {
                $log->requests[] = [CellStreamer::key($cx, $cz), $lod, $epoch];

                return [$cx, $cz, $lod, $epoch];
            },
            $apply !== null ? $apply($log) : static function (int $cx, int $cz, int $lod, mixed $value, int $epoch) use ($log): void {
                $log->applies[] = [CellStreamer::key($cx, $cz), $lod, $epoch];
            },
            static function (int $cx, int $cz) use ($log): void {
                $log->evictions[] = CellStreamer::key($cx, $cz);
            },
            null,
            static fn (): int => $log->clock,
            $budget,
        );

        return [$s, $log];
    }

    private function settle(CellStreamer $s, float $x, float $z, int $max = 100): void
    {
        for ($i = 0; $i < $max; $i++) {
            $s->update($x, $z);
            if ($s->isSettled()) {
                return;
            }
        }
        $this->fail('not settled');
    }

    // ---- reconfigure / degrade ----------------------------------------

    public function testReconfigureShrinksTheRadiusWithoutReloadingWhatStays(): void
    {
        [$s, $log] = $this->rig(self::config());
        $this->settle($s, 550.0, 550.0);
        $this->assertCount(25, $s->residentCells());
        $epoch = $s->epoch();
        $log->requests = [];

        $changed = $s->reconfigure($s->config()->with(loadRadius: 1));
        $this->assertContains('loadRadius', $changed);
        $this->assertContains('unloadRadius', $changed);
        $frame = $s->update(550.0, 550.0);

        $this->assertSame($epoch, $s->epoch(), 'no invalidate');
        $this->assertSame([], $log->requests, 'nothing near is requested again');
        $this->assertSame([], $frame->evicted, 'the ring is kept until the unload ring (load + 1 = 2) is crossed');
        $this->assertCount(25, $s->residentCells());

        // The focus moves one cell: ring 3 of the old focus is now beyond the new unload ring.
        $frame = $s->update(650.0, 550.0);
        $this->assertNotSame([], $frame->evicted);
        foreach ($frame->evicted as $key) {
            [$cx] = array_map('intval', explode(':', $key));
            $this->assertSame(3, $cx, 'only the far column of the old window goes');
        }
        $this->assertSame([], $log->requests, 'the cells that stay were not touched');
    }

    public function testReconfigureGrowsTheRadiusAndRequestsOnlyTheNewRing(): void
    {
        [$s, $log] = $this->rig(self::config(['loadRadius' => 1, 'unloadRadius' => 2]));
        $this->settle($s, 550.0, 550.0);
        $this->assertCount(9, $s->residentCells());
        $log->requests = [];

        $s->reconfigure($s->config()->with(loadRadius: 2));
        $this->settle($s, 550.0, 550.0);

        $this->assertCount(25, $s->residentCells());
        $this->assertCount(16, $log->requests, '25 - 9 cells, each once');
    }

    public function testDegradeDropsOneRingAndRestoreBringsItBack(): void
    {
        [$s, $log] = $this->rig(self::config());
        $this->settle($s, 550.0, 550.0);

        $this->assertTrue($s->degrade());
        $this->assertSame(1, $s->config()->loadRadius);
        $this->assertSame(2, $s->config()->unloadRadius, 'the hysteresis gap is kept');
        $this->assertTrue($s->degrade());
        $this->assertTrue($s->degrade() === false || $s->config()->loadRadius === 0);
        $this->assertSame(0, $s->config()->loadRadius);
        $this->assertFalse($s->degrade(), 'cannot go below 0');

        $this->assertTrue($s->restoreRadius());
        $this->assertSame(2, $s->config()->loadRadius);
        $this->assertSame(3, $s->config()->unloadRadius);
        $this->assertFalse($s->restoreRadius());
    }

    public function testReconfigureCannotMoveTheGrid(): void
    {
        [$s] = $this->rig(self::config());

        $this->expectException(\InvalidArgumentException::class);
        $s->reconfigure(self::config(['cellSize' => 50.0]));
    }

    public function testReconfigureWithTheSameValuesChangesNothing(): void
    {
        [$s] = $this->rig(self::config());

        $this->assertSame([], $s->reconfigure(self::config()));
    }

    public function testReconfigureRaisesTheBudgetsOfAnOwnedBudget(): void
    {
        $perFrame = static function (\stdClass $log): \Closure {
            return static function (int $cx, int $cz, int $lod, mixed $value, int $epoch) use ($log): void {
                $log->applies[] = [CellStreamer::key($cx, $cz), $lod, $epoch];
            };
        };
        [$s, $log] = $this->rig(self::config(['uploadBudgetBytes' => 4000, 'loadRadius' => 1, 'unloadRadius' => 2]), null, 'bake', $perFrame);
        $s->update(550.0, 550.0);
        $first = $s->update(550.0, 550.0);
        $this->assertCount(1, $first->applied, '4000 byte budget, 4000 byte cells: one per frame');

        $s->reconfigure($s->config()->with(uploadBudgetBytes: 100_000));
        $next = $s->update(550.0, 550.0);
        $this->assertGreaterThan(1, count($next->applied));
    }

    // ---- forget / per-cell invalidate ------------------------------------

    public function testForgetEvictsTheCellAndRequestsItAgain(): void
    {
        [$s, $log] = $this->rig(self::config(['loadRadius' => 1, 'unloadRadius' => 2]));
        $this->settle($s, 550.0, 550.0);
        $log->requests = [];

        $this->assertTrue($s->forget(5, 5));
        $this->assertSame(['5:5'], $log->evictions);
        $this->assertFalse($s->forget(40, 40), 'unknown cell');
        $this->settle($s, 550.0, 550.0);

        $this->assertSame([['5:5', 0, 1]], $log->requests);
        $this->assertTrue($s->isResident(5, 5));
    }

    public function testForgetCancelsAJobInFlightAndTheNewOneCanBeSubmittedAtOnce(): void
    {
        $pool = $this->pool(0);   // inline, nothing runs until the cap lets it: jobs stay pending
        [$s, $log] = $this->rig(self::config(['loadRadius' => 0, 'unloadRadius' => 1]), $pool);
        $s->update(550.0, 550.0);
        $this->assertSame([['5:5', 0, 1]], $log->requests);

        $s->forget(5, 5);
        $s->update(550.0, 550.0);

        $this->assertCount(2, $log->requests, 'asked for again, the first request was cancelled');
    }

    public function testInvalidateCellReplacesOnlyThatCellAndKeepsDrawingTheOldContent(): void
    {
        [$s, $log] = $this->rig(self::config(['loadRadius' => 1, 'unloadRadius' => 2]), null, 'bake', static function (\stdClass $log): \Closure {
            return static function (int $cx, int $cz, int $lod, mixed $value, int $epoch) use ($log): void {
                $log->applies[] = [CellStreamer::key($cx, $cz), $lod, $epoch];
            };
        });
        $this->settle($s, 550.0, 550.0);
        $log->requests = [];
        $log->applies = [];
        $epoch = $s->epoch();

        $this->assertTrue($s->invalidateCell(6, 5));
        $this->assertTrue($s->isResident(6, 5), 'the old content keeps drawing');
        $this->assertFalse($s->isSettled());
        $this->assertSame([], $log->evictions);
        $this->settle($s, 550.0, 550.0);

        $this->assertSame([['6:5', 0, $epoch]], $log->requests);
        $this->assertSame([['6:5', 0, $epoch]], $log->applies);
        $this->assertSame($epoch, $s->epoch());
    }

    public function testInvalidateCellWithDropEvictsAtOnce(): void
    {
        [$s, $log] = $this->rig(self::config(['loadRadius' => 1, 'unloadRadius' => 2]));
        $this->settle($s, 550.0, 550.0);

        $s->invalidateCell(5, 5, true);

        $this->assertSame(['5:5'], $log->evictions);
        $this->assertFalse($s->isResident(5, 5));
        $this->assertContains('5:5', $s->update(550.0, 550.0)->evicted);
    }

    // ---- teleport -----------------------------------------------------------

    public function testResetTrackingStopsATeleportBeingReadAsAMovementDirection(): void
    {
        $cfg = self::config(['loadRadius' => 1, 'unloadRadius' => 2, 'prefetchRadius' => 1, 'prefetchDistance' => 3.0, 'gridWidth' => 40, 'gridHeight' => 40]);

        [$a] = $this->rig($cfg);
        $a->update(250.0, 250.0);
        $a->update(2250.0, 250.0);   // teleport 20 cells east, no reset: heading east, look-ahead 3 cells further
        $aheadWithout = array_keys($a->wantedCells());

        [$b] = $this->rig($cfg);
        $b->update(250.0, 250.0);
        $b->resetTracking();
        $b->update(2250.0, 250.0);
        $aheadWith = array_keys($b->wantedCells());

        $this->assertContains('25:2', $aheadWithout, 'the jump became a heading: a look-ahead cell 3 cells east of the target');
        $this->assertNotContains('25:2', $aheadWith);
        $this->assertCount(9, $aheadWith, 'only the 3 x 3 window around the target');
    }

    // ---- epoch floor ----------------------------------------------------------

    public function testAStreamerStartsAboveTheFloorOfAUsedPool(): void
    {
        $pool = $this->pool();
        [$first, $log1] = $this->rig(self::config(['loadRadius' => 0, 'unloadRadius' => 1]), $pool);
        $first->update(550.0, 550.0);
        $first->invalidate();
        $first->invalidate();
        $first->invalidate();
        $this->assertGreaterThanOrEqual(4, $pool->epochFloor('bake'));

        [$second, $log2] = $this->rig(self::config(['loadRadius' => 0, 'unloadRadius' => 1]), $pool);
        $this->assertGreaterThanOrEqual($pool->epochFloor('bake'), $second->epoch());
        $this->settle($second, 550.0, 550.0);

        $this->assertTrue($second->isResident(5, 5), 'the second streamer loads instead of every submit being refused');
    }

    public function testAStreamerHealsWhenSomebodyElseRaisesItsFloor(): void
    {
        $pool = $this->pool();
        [$s, $log] = $this->rig(self::config(['loadRadius' => 0, 'unloadRadius' => 1]), $pool);
        $s->update(550.0, 550.0);
        $pool->cancelOlderThan(50, 'bake');

        $s->forget(5, 5);
        $this->settle($s, 550.0, 550.0);

        $this->assertTrue($s->isResident(5, 5));
        $this->assertGreaterThanOrEqual(50, $s->epoch());
    }

    // ---- lanes / shared pool --------------------------------------------------

    public function testTwoStreamersOnOnePoolKeepTheirOwnResultsAndFloors(): void
    {
        $pool = $this->pool();
        [$a, $logA] = $this->rig(self::config(['loadRadius' => 1, 'unloadRadius' => 2]), $pool, 'bake');
        [$b, $logB] = $this->rig(self::config(['loadRadius' => 0, 'unloadRadius' => 1]), $pool, 'bake2');

        $a->update(550.0, 550.0);
        $b->update(950.0, 950.0);
        $b->invalidate();                 // raises ONLY lane bake2
        $this->settle($a, 550.0, 550.0);
        $this->settle($b, 950.0, 950.0);

        $this->assertCount(9, $a->residentCells(), 'streamer a lost nothing to the invalidate of b');
        $this->assertCount(1, $b->residentCells());
        $this->assertSame(1, $a->epoch());
        $this->assertSame(2, $b->epoch());
    }

    // ---- sizeOf ----------------------------------------------------------------

    public function testDefaultSizeSumsStringsAtAnyDepth(): void
    {
        $package = ['meshes' => [['p' => str_repeat('a', 100), 'n' => 'mesh'], ['p' => str_repeat('b', 50)]], 'lib' => ['k' => str_repeat('c', 10)], 'boxes' => str_repeat('d', 5), 'count' => 3, 'f' => 1.5];

        $this->assertSame(100 + 4 + 50 + 10 + 5, CellStreamer::defaultSize($package));
        $this->assertSame(7, CellStreamer::defaultSize('1234567'));
        $this->assertSame(0, CellStreamer::defaultSize(42));
        $this->assertSame(0, CellStreamer::defaultSize([]));
    }

    // ---- stepped installs ------------------------------------------------------------

    /** apply that installs a cell in `$steps` slices of `$stepNs` each. */
    private static function stepped(int $steps, int $stepNs): \Closure
    {
        return static function (\stdClass $log) use ($steps, $stepNs): \Closure {
            $log->steps = [];

            return static function (int $cx, int $cz, int $lod, mixed $value, int $epoch) use ($log, $steps, $stepNs): \Generator {
                $key = CellStreamer::key($cx, $cz);
                try {
                    for ($i = 0; $i < $steps; $i++) {
                        $log->clock += $stepNs;
                        $log->steps[] = [$key, $i, $log->frame];
                        yield;
                    }
                    $log->applies[] = [$key, $lod, $epoch];
                } finally {
                    $log->finally[] = $key;
                }
            };
        };
    }

    public function testASteppedInstallSpreadsOverFramesAndTheCellIsResidentOnlyWhenItEnds(): void
    {
        // 5 slices of 1 ms (plus the resume that ends the generator) under a 2.5 ms frame budget: 3 resumes per frame.
        [$s, $log] = $this->rig(self::config(['loadRadius' => 0, 'unloadRadius' => 1, 'frameBudgetMs' => 2.5]), null, 'bake', self::stepped(5, 1_000_000));
        $log->finally = [];

        $log->frame = 1;
        $f1 = $s->update(550.0, 550.0);   // submit
        $log->frame = 2;
        $f2 = $s->update(550.0, 550.0);   // collect, start, run 3 steps
        $this->assertSame(3, $f2->installSteps);
        $this->assertFalse($s->isResident(5, 5));
        $this->assertTrue($s->isInstalling(5, 5));
        $this->assertSame([], $f2->applied);
        $this->assertSame(1, $f2->outstanding);

        $log->frame = 3;
        $f3 = $s->update(550.0, 550.0);
        $this->assertTrue($s->isResident(5, 5));
        $this->assertSame([['5:5', 0]], $f3->applied);
        $this->assertSame([['5:5', 0, 1]], $log->applies);
        $this->assertTrue($s->isSettled());
        $this->assertSame(5, count($log->steps));
    }

    public function testTheFirstStepOfAFrameAlwaysRunsEvenWithoutTimeBudget(): void
    {
        [$s, $log] = $this->rig(self::config(['loadRadius' => 0, 'unloadRadius' => 1, 'frameBudgetMs' => 0.001]), null, 'bake', self::stepped(4, 5_000_000));
        $s->update(550.0, 550.0);
        $frames = 0;
        while (!$s->isResident(5, 5) && $frames++ < 10) {
            $f = $s->update(550.0, 550.0);
            $this->assertLessThanOrEqual(1, $f->installSteps, 'one step per frame when each step overshoots');
        }
        $this->assertTrue($s->isResident(5, 5));
    }

    public function testEvictingAHalfInstalledCellCallsEvictAndDropsTheGenerator(): void
    {
        [$s, $log] = $this->rig(self::config(['loadRadius' => 0, 'unloadRadius' => 0, 'frameBudgetMs' => 1.5]), null, 'bake', self::stepped(10, 1_000_000));
        $log->finally = [];
        $s->update(550.0, 550.0);
        $s->update(550.0, 550.0);
        $this->assertTrue($s->isInstalling(5, 5));

        $frame = $s->update(1550.0, 550.0);   // the focus leaves

        $this->assertFalse($s->isInstalling(5, 5));
        $this->assertContains('5:5', $log->evictions, 'the half-installed cell is rolled back through evict');
        $this->assertContains('5:5', $frame->evicted);
        $this->assertContains('5:5', $log->finally, 'the generator was destroyed, its finally block ran');
        $this->assertSame([], $log->applies, 'it never finished');
    }

    public function testInvalidateAbortsAnInstallInSteps(): void
    {
        [$s, $log] = $this->rig(self::config(['loadRadius' => 0, 'unloadRadius' => 1, 'frameBudgetMs' => 1.5]), null, 'bake', self::stepped(10, 1_000_000));
        $log->finally = [];
        $s->update(550.0, 550.0);
        $s->update(550.0, 550.0);
        $this->assertTrue($s->isInstalling(5, 5));

        $s->invalidate();

        $this->assertFalse($s->isInstalling(5, 5));
        $this->assertContains('5:5', $log->evictions);
        $this->assertSame([], $log->applies);
    }

    public function testClearAndForgetAbortASteppedInstall(): void
    {
        foreach (['clear', 'forget'] as $how) {
            [$s, $log] = $this->rig(self::config(['loadRadius' => 0, 'unloadRadius' => 1, 'frameBudgetMs' => 1.5]), null, 'bake', self::stepped(10, 1_000_000));
            $s->update(550.0, 550.0);
            $s->update(550.0, 550.0);
            $this->assertTrue($s->isInstalling(5, 5), $how);

            if ($how === 'clear') {
                $this->assertSame(['5:5'], $s->clear());
            } else {
                $this->assertTrue($s->forget(5, 5));
            }
            $this->assertFalse($s->isInstalling(5, 5), $how);
            $this->assertSame(['5:5'], $log->evictions, $how);
        }
    }

    // ---- shared budget, stats ------------------------------------------------------------

    public function testTwoStreamersDrawFromOneSharedBudget(): void
    {
        $pool = $this->pool();
        $clockLog = new \stdClass();
        $clockLog->t = 0;
        $budget = new FrameBudget(1000.0, 5000, static fn (): int => $clockLog->t);
        [$a, $logA] = $this->rig(self::config(['loadRadius' => 0, 'unloadRadius' => 1]), $pool, 'bake', null, $budget);
        [$b, $logB] = $this->rig(self::config(['loadRadius' => 0, 'unloadRadius' => 1]), $pool, 'bake2', null, $budget);

        $budget->begin();
        $a->update(550.0, 550.0);
        $b->update(550.0, 550.0);
        $budget->begin();
        $fa = $a->update(550.0, 550.0);
        $fb = $b->update(550.0, 550.0);

        // 4000-byte cells, 5000-byte budget: a installs (first of the frame), b does not fit.
        $this->assertCount(1, $fa->applied);
        $this->assertSame([], $fb->applied);
        $this->assertSame(4000, $budget->usedBytes());

        $budget->begin();
        $fb2 = $b->update(550.0, 550.0);
        $this->assertCount(1, $fb2->applied, 'b gets its turn next frame');
    }

    public function testStatsReportResidencyAndTotals(): void
    {
        [$s, $log] = $this->rig(self::config(['loadRadius' => 1, 'unloadRadius' => 2]));
        $this->settle($s, 550.0, 550.0);

        $st = $s->stats();
        $this->assertSame(9, $st->resident);
        $this->assertSame(9, $st->wanted);
        $this->assertSame(9, $st->requestedTotal);
        $this->assertSame(9, $st->appliedTotal);
        $this->assertSame(9 * CellBakeJob::FULL_BYTES, $st->residentBytes);
        $this->assertSame($st->residentBytes, $s->residentBytes());
        $this->assertSame(0, $st->inFlight);
        $this->assertStringContainsString('9/9 resident', $st->line());

        $s->forget(5, 5);
        $this->assertSame(8 * CellBakeJob::FULL_BYTES, $s->residentBytes());
    }
}
