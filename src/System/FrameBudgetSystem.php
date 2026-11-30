<?php

declare(strict_types=1);

namespace PHPolygon\System;

use Closure;
use Fiber;
use PHPolygon\ECS\AbstractSystem;
use PHPolygon\ECS\World;
use PHPolygon\Runtime\FrameBudgetRunner;

/**
 * Drives a {@see FrameBudgetRunner} from the world: asks for the signature of the
 * job's inputs, (re)starts the job when it changed and otherwise runs it for one
 * budget. The frame that (re)starts does no job work.
 *
 * ```php
 * $world->addSystem(new FrameBudgetSystem(
 *     signature: fn () => [$session->state, $forecast->signature()],
 *     job: fn () => new Fiber($forecast->compute(...)),
 * ));
 * ```
 *
 * By default it runs in the render phase, once per rendered frame. With
 * $perTick it runs in update(), once per simulation tick - with a fixed timestep
 * that is several budgets in a slow frame, and headless code that only updates
 * the world drives it too.
 *
 * Removing the system or clearing the world abandons the job; after a clear the
 * next frame starts it again.
 */
final class FrameBudgetSystem extends AbstractSystem
{
    /** @var Closure(): mixed */
    private readonly Closure $signature;

    /** @var Closure(): (Fiber<mixed, mixed, mixed, mixed>|null) */
    private readonly Closure $job;

    /**
     * @param Closure(): mixed $signature what the job depends on, compared with `!==`
     * @param Closure(): (Fiber<mixed, mixed, mixed, mixed>|null) $job a new, unstarted
     *     job for the current inputs, null when there is nothing to do
     */
    public function __construct(
        Closure $signature,
        Closure $job,
        private readonly FrameBudgetRunner $runner = new FrameBudgetRunner(),
        private readonly bool $perTick = false,
    ) {
        $this->signature = $signature;
        $this->job = $job;
    }

    public function update(World $world, float $dt): void
    {
        if ($this->perTick) {
            $this->step();
        }
    }

    public function render(World $world): void
    {
        if (!$this->perTick) {
            $this->step();
        }
    }

    /** Whether a job is waiting to be run further. */
    public function pending(): bool
    {
        return $this->runner->pending();
    }

    public function unregister(World $world): void
    {
        $this->runner->stop();
    }

    public function onWorldClear(World $world): void
    {
        $this->runner->stop();
    }

    private function step(): void
    {
        if (!$this->runner->sync(($this->signature)(), $this->job)) {
            $this->runner->advance();
        }
    }
}
