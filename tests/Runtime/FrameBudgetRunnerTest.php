<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Runtime;

use Fiber;
use PHPUnit\Framework\TestCase;
use PHPolygon\Runtime\FrameBudgetRunner;
use RuntimeException;

final class FrameBudgetRunnerTest extends TestCase
{
    /** Fake time: every slice of the counting job costs $cost nanoseconds. */
    private int $now = 0;

    /** @var list<string> */
    private array $trace = [];

    private function runner(int $budget, ?\Closure $resume = null): FrameBudgetRunner
    {
        return new FrameBudgetRunner($budget, $resume, fn (): int => $this->now);
    }

    /** @return Fiber<mixed, mixed, mixed, mixed> */
    private function job(int $slices, int $cost = 10, string $name = 'job'): Fiber
    {
        return new Fiber(function () use ($slices, $cost, $name): void {
            try {
                for ($i = 1; $i <= $slices; $i++) {
                    $this->now += $cost;
                    $this->trace[] = "$name$i";
                    if ($i < $slices) {
                        Fiber::suspend();
                    }
                }
            } finally {
                $this->trace[] = "$name:end";
            }
        });
    }

    public function testSlicesRunUntilTheBudgetIsSpentAndTheLastOneMayOverrun(): void
    {
        $runner = $this->runner(25);
        $runner->start($this->job(7));
        self::assertSame([], $this->trace, 'start() runs nothing');

        self::assertTrue($runner->advance());
        self::assertSame(['job1', 'job2', 'job3'], $this->trace);
        self::assertTrue($runner->advance());
        self::assertCount(6, $this->trace);
        self::assertFalse($runner->advance());
        self::assertSame(['job7', 'job:end'], array_slice($this->trace, -2));
        self::assertFalse($runner->pending());
        self::assertFalse($runner->advance());
    }

    public function testAtLeastOneSlicePerCallEvenWithoutBudget(): void
    {
        $runner = $this->runner(0);
        $runner->start($this->job(3, 1000));

        $runner->advance();
        self::assertSame(['job1'], $this->trace);
        $runner->advance();
        self::assertSame(['job1', 'job2'], $this->trace);
    }

    public function testRealTimeDefaultsFinishAJob(): void
    {
        $runner = new FrameBudgetRunner();
        $runner->start($this->job(50, 0));
        $calls = 0;
        while ($runner->advance()) {
            $calls++;
            self::assertLessThan(60, $calls);
        }
        self::assertContains('job:end', $this->trace);
    }

    /** A checkpoint that only suspends while its fiber is being driven by a certain caller. */
    public function testCheckpointsThatNeedTheirOwnResumeHook(): void
    {
        $driven = null;
        $point = static function () use (&$driven): void {
            if ($driven !== null && Fiber::getCurrent() === $driven) {
                Fiber::suspend();
            }
        };
        $advance = static function (Fiber $fiber) use (&$driven): void {
            $driven = $fiber;
            try {
                $fiber->isStarted() ? $fiber->resume() : $fiber->start();
            } finally {
                $driven = null;
            }
        };
        $done = 0;
        $job = static function () use ($point, &$done): void {
            for ($i = 0; $i < 4; $i++) {
                $point();
                $done++;
            }
        };

        $runner = $this->runner(0, $advance);
        $runner->start(new Fiber($job));
        $calls = 0;
        do {
            $pending = $runner->advance();
            $calls++;
        } while ($pending);
        self::assertSame(5, $calls);
        self::assertSame(4, $done);

        // Without the hook the same checkpoints are no-ops: everything runs in one slice.
        $done = 0;
        $plain = $this->runner(0);
        $plain->start(new Fiber($job));
        self::assertFalse($plain->advance());
        self::assertSame(4, $done);
    }

    public function testSyncRestartsOnlyWhenTheSignatureChanges(): void
    {
        $runner = $this->runner(0);
        $made = 0;
        $factory = function () use (&$made): Fiber {
            $made++;

            return $this->job(5, 10, "j$made-");
        };

        self::assertTrue($runner->sync('a', $factory));
        self::assertSame([], $this->trace, 'a restart runs nothing');
        self::assertFalse($runner->sync('a', $factory));
        $runner->advance();
        self::assertTrue($runner->sync('b', $factory));
        self::assertSame(['j1-1', 'j1-:end'], $this->trace, 'the abandoned job ran its finally block');
        self::assertSame(2, $made);
        $runner->advance();
        self::assertSame('j2-1', $this->trace[2]);
    }

    public function testAnArraySignatureComparesObjectsByIdentity(): void
    {
        $runner = $this->runner(0);
        $made = 0;
        $factory = static function () use (&$made): ?Fiber {
            $made++;

            return null;
        };
        $first = (object) ['day' => 1];

        $runner->sync([$first, 'x'], $factory);
        $runner->sync([$first, 'x'], $factory);
        self::assertSame(1, $made);
        $runner->sync([clone $first, 'x'], $factory);
        self::assertSame(2, $made);
        self::assertFalse($runner->pending());
    }

    public function testAFinishedJobIsNotRestartedForTheSameSignature(): void
    {
        $runner = $this->runner(1000);
        $factory = fn (): Fiber => $this->job(1);
        $runner->sync('a', $factory);
        self::assertFalse($runner->advance());
        self::assertFalse($runner->sync('a', $factory));
    }

    public function testStopAbandonsReleasesAndForgetsTheSignature(): void
    {
        $runner = $this->runner(0);
        $job = $this->job(5);
        $runner->sync('a', static fn (): Fiber => $job);
        $runner->advance();
        $weak = \WeakReference::create($job);
        unset($job);
        // The factory closure of the first call is gone; only the runner holds the fiber.
        $runner->stop();
        gc_collect_cycles();

        self::assertNull($weak->get());
        self::assertSame(['job1', 'job:end'], $this->trace);
        self::assertFalse($runner->pending());
        self::assertTrue($runner->sync('a', fn (): Fiber => $this->job(1)));
    }

    public function testAnExceptionDropsTheJobAndReachesTheCaller(): void
    {
        $runner = $this->runner(1000);
        $factory = static fn (): Fiber => new Fiber(static function (): void {
            Fiber::suspend();
            throw new RuntimeException('broken');
        });
        $runner->sync('a', $factory);
        try {
            $runner->advance();
            self::fail('The exception must reach the caller.');
        } catch (RuntimeException $e) {
            self::assertSame('broken', $e->getMessage());
        }
        self::assertFalse($runner->pending());
        self::assertFalse($runner->sync('a', $factory), 'not retried for the same inputs');
        self::assertFalse($runner->advance());
    }

    public function testAJobMayStopItsOwnRunner(): void
    {
        $runner = $this->runner(1000);
        $after = false;
        $runner->start(new Fiber(static function () use ($runner, &$after): void {
            $runner->stop();
            $runner->advance();
            Fiber::suspend();
            $after = true;
        }));

        self::assertFalse($runner->advance());
        self::assertFalse($after);
    }

    public function testAJobAlreadyFinishedIsDropped(): void
    {
        $job = $this->job(1);
        $job->start();
        $runner = $this->runner(10);
        $runner->start($job);

        self::assertFalse($runner->advance());
    }
}
