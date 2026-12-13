<?php

declare(strict_types=1);

namespace PHPolygon\Runtime;

/**
 * Keeps the window answering during long synchronous work. A desktop system marks a window
 * as not responding when its message queue is not served for a few seconds, which a large
 * world build or bake does easily.
 *
 * Long loops call {@see beat()}; it is throttled, so calling it per item is fine, and does
 * nothing until the engine installed a pulse (headless runs, tests, worker threads).
 */
final class Heartbeat
{
    /** @var (\Closure(): void)|null */
    private static ?\Closure $pulse = null;

    private static int $intervalNs = 0;

    private static int $last = 0;

    private static bool $beating = false;

    /**
     * @param (callable(): void)|null $pulse serves the window's messages; null removes it
     */
    public static function install(?callable $pulse, float $intervalSeconds = 0.1): void
    {
        self::$pulse = $pulse === null ? null : $pulse(...);
        self::$intervalNs = (int) ($intervalSeconds * 1e9);
        self::$last = 0;
    }

    public static function beat(): void
    {
        if (self::$pulse === null || self::$beating) {
            return;
        }
        $now = hrtime(true);
        if ($now - self::$last < self::$intervalNs) {
            return;
        }
        self::$last = $now;
        self::$beating = true; // a pulse that triggers long work must not recurse
        try {
            (self::$pulse)();
        } finally {
            self::$beating = false;
        }
    }
}