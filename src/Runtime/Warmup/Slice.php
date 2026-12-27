<?php

declare(strict_types=1);

namespace PHPolygon\Runtime\Warmup;

/**
 * The pause points of work that runs in time slices ({@see SlicedWarmupTask}).
 *
 * Long pure-PHP work (building a scene, generating meshes) calls {@see point()} often and at places where it may be
 * left for a frame; the engine does so in `SceneBuilder::entity()` and `MeshRegistry::register()`. Outside a sliced
 * task the call does nothing.
 *
 * Between two slices other code runs (the splash, a notice screen): the sliced work must not share state with it
 * that either side changes.
 */
final class Slice
{
    /**
     * The fiber of the slice running now; only it pauses.
     *
     * @var \Fiber<void, void, void, void>|null
     */
    private static ?\Fiber $fiber = null;

    private static float $deadline = 0.0;

    /** @var (\Closure(): float)|null seconds */
    private static ?\Closure $clock = null;

    /** Stretches that must not be left are running, this many deep. */
    private static int $held = 0;

    private function __construct() {}

    public static function point(): void
    {
        if (self::pausable() && self::now() >= self::$deadline) {
            \Fiber::suspend();
        }
    }

    /**
     * Hand the frame back now, whatever is left of the slice: for work that waits for something else.
     *
     * @return bool false outside a sliced task (and in an uninterrupted stretch): the caller waits on itself
     */
    public static function pause(): bool
    {
        if (!self::pausable()) {
            return false;
        }
        \Fiber::suspend();
        return true;
    }

    /**
     * Run something that must not be left halfway, e.g. putting a built scene into the world the screens update.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public static function uninterrupted(\Closure $work): mixed
    {
        self::$held++;
        try {
            return $work();
        } finally {
            self::$held--;
        }
    }

    private static function pausable(): bool
    {
        return self::$fiber !== null && self::$held === 0 && \Fiber::getCurrent() === self::$fiber;
    }

    /**
     * Start or continue a fiber for one slice.
     *
     * @internal
     * @param \Fiber<void, void, void, void> $fiber
     * @param (\Closure(): float)|null $clock
     */
    public static function run(\Fiber $fiber, float $seconds, ?\Closure $clock): void
    {
        [$outerFiber, $outerDeadline, $outerClock] = [self::$fiber, self::$deadline, self::$clock];
        self::$fiber = $fiber;
        self::$clock = $clock;
        self::$deadline = self::now() + $seconds;
        try {
            $fiber->isStarted() ? $fiber->resume() : $fiber->start();
        } finally {
            [self::$fiber, self::$deadline, self::$clock] = [$outerFiber, $outerDeadline, $outerClock];
        }
    }

    private static function now(): float
    {
        return self::$clock !== null ? (self::$clock)() : hrtime(true) / 1e9;
    }
}
