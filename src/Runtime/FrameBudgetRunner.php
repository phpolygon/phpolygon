<?php

declare(strict_types=1);

namespace PHPolygon\Runtime;

use Closure;
use Fiber;

/**
 * Spreads an expensive job over many frames: the job runs in a {@see Fiber} and
 * suspends itself at its checkpoints, the runner resumes it each
 * {@see advance()} until a time budget is spent. The job needs no engine type: any
 * `Fiber::suspend()` is a checkpoint, however deep in its call stack. Values it
 * suspends or returns with are ignored; hand results over through whatever the job
 * writes to (a cache, an object).
 *
 * ```php
 * $runner = new FrameBudgetRunner(budgetNs: 3_000_000);
 * // once per frame:
 * if (!$runner->sync($inputsSignature, fn () => new Fiber($expensiveWork))) {
 *     $runner->advance();
 * }
 * ```
 *
 * Code whose checkpoints only suspend while they know their fiber is being driven
 * (so the same code can run unsliced elsewhere) passes its own `$resume` closure;
 * it must start or resume the fiber and return once it suspended or finished.
 *
 * Budget: every {@see advance()} runs at least one slice, and a slice cannot be
 * interrupted, so the last one may overrun the budget.
 *
 * Abandoning: {@see stop()}, {@see start()} and a changed signature drop the
 * fiber. PHP then unwinds a suspended fiber, running its `finally` blocks, as soon
 * as nothing else holds it; such a block must not suspend. A job only prepares
 * results early: the game has to be correct when it never finishes.
 *
 * An exception from the job drops it and reaches the caller of {@see advance()}.
 * The signature is kept, so the same job is not retried until it changes.
 *
 * For one-off start-up work behind a loading screen see
 * {@see Warmup\WarmupRunner} (generator based).
 */
final class FrameBudgetRunner
{
    public const DEFAULT_BUDGET_NS = 3_000_000;

    /** @var Fiber<mixed, mixed, mixed, mixed>|null */
    private ?Fiber $job = null;

    private bool $synced = false;
    private mixed $signature = null;
    private bool $advancing = false;

    /** @var Closure(Fiber<mixed, mixed, mixed, mixed>): void */
    private readonly Closure $resume;

    /** @var Closure(): int */
    private readonly Closure $clock;

    /**
     * @param int $budgetNs time per {@see advance()} in nanoseconds; 0 runs exactly one slice
     * @param (Closure(Fiber<mixed, mixed, mixed, mixed>): void)|null $resume runs one slice;
     *     null starts or resumes the fiber
     * @param (Closure(): int)|null $clock nanoseconds, for tests; null = hrtime
     */
    public function __construct(
        public readonly int $budgetNs = self::DEFAULT_BUDGET_NS,
        ?Closure $resume = null,
        ?Closure $clock = null,
    ) {
        $this->resume = $resume ?? static function (Fiber $fiber): void {
            if (!$fiber->isStarted()) {
                $fiber->start();
            } elseif ($fiber->isSuspended()) {
                $fiber->resume();
            }
        };
        $this->clock = $clock ?? static fn(): int => (int) hrtime(true);
    }

    /**
     * Take a new job, abandoning a pending one. Nothing runs before the next
     * {@see advance()}.
     *
     * @param Fiber<mixed, mixed, mixed, mixed> $job not started, or suspended
     */
    public function start(Fiber $job): void
    {
        $this->job = $job;
    }

    /**
     * Restart when the job's inputs changed: if $signature differs (`!==`) from the
     * one of the last call, the pending job is abandoned and $factory makes the new
     * one (null: nothing to do). An array signature compares its objects by
     * identity, so `[$source, $summary]` also restarts when the source object is
     * replaced. Nothing of the new job runs in this call.
     *
     * @param Closure(): (Fiber<mixed, mixed, mixed, mixed>|null) $factory
     * @return bool whether it restarted; callers that skip {@see advance()} then
     *     keep the setup frame free of job work
     */
    public function sync(mixed $signature, Closure $factory): bool
    {
        if ($this->synced && $signature === $this->signature) {
            return false;
        }
        $this->job = null;
        $this->job = $factory();
        $this->synced = true;
        $this->signature = $signature;

        return true;
    }

    /**
     * Run slices of the job until the budget is spent or it is finished, at least
     * one. Does nothing when called from inside the job.
     *
     * @return bool whether work is left
     */
    public function advance(): bool
    {
        if ($this->advancing) {
            return $this->pending();
        }
        $job = $this->job;
        if ($job === null) {
            return false;
        }
        $this->advancing = true;
        try {
            $end = ($this->clock)() + $this->budgetNs;
            // The job may stop or replace itself during a slice.
            while ($this->job === $job) {
                if (!$job->isTerminated()) {
                    ($this->resume)($job);
                }
                if ($job->isTerminated()) {
                    if ($this->job === $job) {
                        $this->job = null;
                    }
                    break;
                }
                if (($this->clock)() >= $end) {
                    break;
                }
            }
        } catch (\Throwable $e) {
            if ($this->job === $job) {
                $this->job = null;
            }
            throw $e;
        } finally {
            $this->advancing = false;
        }

        return $this->job !== null;
    }

    /** Whether a job is waiting to be run further. */
    public function pending(): bool
    {
        return $this->job !== null;
    }

    /** Abandon the job and forget the signature: the next {@see sync()} starts afresh. */
    public function stop(): void
    {
        $this->synced = false;
        $this->signature = null;
        $this->job = null;
    }
}
