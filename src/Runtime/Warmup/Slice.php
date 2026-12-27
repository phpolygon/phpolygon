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

    private function __construct() {}

    public static function point(): void
    {
        if (self::$fiber === null || \Fiber::getCurrent() !== self::$fiber) {
            return;
        }
        if (self::now() >= self::$deadline) {
            \Fiber::suspend();
        }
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
