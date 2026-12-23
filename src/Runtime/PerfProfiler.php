<?php

declare(strict_types=1);

namespace PHPolygon\Runtime;

/**
 * Lightweight profiling facade for Engine and Game code.
 *
 * Use begin()/end() pairs or section() around hot paths. When no profiling
 * extension is active, every call is a single bool check and a no-op so the
 * markers stay safe to leave in shipping code.
 *
 * Activation:
 *   - SPX:     SPX_ENABLED=1 php examples/...
 *   - Excimer: PHPOLYGON_EXCIMER=1 php examples/...
 *   - Both off in production. Status frozen at first access.
 *
 * Section names use dot notation, e.g. "render3d.flush", "ecs.system.PhysicsSystem".
 */
final class PerfProfiler
{
    private const BACKEND_NONE = 0;
    private const BACKEND_SPX = 1;
    private const BACKEND_EXCIMER = 2;
    /**
     * Native backend: accumulate begin()/end() sections via hrtime only, with
     * no external profiling extension. Activated by PHPOLYGON_PROFILE=1. This
     * is what powers the built-in PerfOverlay's per-system breakdown on
     * platforms where SPX/Excimer are unavailable (e.g. Windows).
     */
    private const BACKEND_NATIVE = 3;

    private static int $backend = -1;

    /** @var array<string, array{0:int,1:int}> Per-section accumulator: [callCount, totalNanos] */
    private static array $sections = [];

    /** @var array<int, array{name:string, start:int}> Open begin() stack */
    private static array $stack = [];

    private static ?\ExcimerProfiler $excimer = null;

    /**
     * Frame timeline ({@see startTimeline()}): every begin()/end() pair with its start, end and depth, grouped by frame.
     *
     * @var array{limit:int, skip:int, seen:int, base:int, open:bool, done:bool, frames:list<array{start:int, end:int}>, events:list<array{frame:int, name:string, start:int, end:int, depth:int}>}|null
     */
    private static ?array $timeline = null;

    /** @var array{0:int,1:int}|null Last GC snapshot: [runs, collected] */
    private static ?array $gcBaseline = null;

    public static function isActive(): bool
    {
        return self::backend() !== self::BACKEND_NONE;
    }

    public static function begin(string $section): void
    {
        if (self::backend() === self::BACKEND_NONE) {
            return;
        }

        self::$stack[] = ['name' => $section, 'start' => (int) hrtime(true)];

        if (self::$backend === self::BACKEND_SPX && \function_exists('spx_report_user_event')) {
            \spx_report_user_event($section . '.begin');
        }
    }

    public static function end(): void
    {
        if (self::backend() === self::BACKEND_NONE || self::$stack === []) {
            return;
        }

        $frame = \array_pop(self::$stack);
        $name = $frame['name'];
        $now = (int) hrtime(true);
        $elapsed = $now - $frame['start'];
        if (self::$timeline !== null && self::$timeline['open']) {
            self::$timeline['events'][] = [
                'frame' => \count(self::$timeline['frames']) - 1,
                'name' => $name,
                'start' => $frame['start'] - self::$timeline['base'],
                'end' => $now - self::$timeline['base'],
                'depth' => \count(self::$stack),
            ];
        }

        if (!isset(self::$sections[$name])) {
            self::$sections[$name] = [0, 0];
        }
        self::$sections[$name][0]++;
        self::$sections[$name][1] += $elapsed;

        if (self::$backend === self::BACKEND_SPX && \function_exists('spx_report_user_event')) {
            \spx_report_user_event($name . '.end');
        }
    }

    /**
     * Starts recording a frame timeline: every section with its start and end time, in order, per frame, so that the
     * time no section covers shows up ({@see PerfTimeline::analyse()}). Frames are delimited by {@see frameMark()}.
     * Turns the native backend on when no profiling backend is active.
     *
     * @param int $frames how many frames to record
     * @param int $skip frame marks to ignore first (loading, warm-up)
     */
    public static function startTimeline(int $frames = 120, int $skip = 120): void
    {
        if (self::backend() === self::BACKEND_NONE) {
            self::$backend = self::BACKEND_NATIVE;
        }
        self::$timeline = [
            'limit' => $frames, 'skip' => $skip, 'seen' => 0, 'base' => (int) hrtime(true),
            'open' => false, 'done' => false, 'frames' => [], 'events' => [],
        ];
    }

    /** Marks the start of a frame (and the end of the one before). A no-op unless a timeline is recording. */
    public static function frameMark(): void
    {
        $t = self::$timeline;
        if ($t === null || $t['done']) {
            return;
        }
        $now = (int) hrtime(true) - $t['base'];
        if ($t['open']) {
            $last = \count($t['frames']) - 1;
            $t['frames'][$last] = ['start' => $t['frames'][$last]['start'], 'end' => $now];
            $t['open'] = false;
            if (\count($t['frames']) >= $t['limit']) {
                $t['done'] = true;
                self::$timeline = $t;

                return;
            }
        }
        if ($t['seen']++ >= $t['skip']) {
            $t['frames'][] = ['start' => $now, 'end' => $now];
            $t['open'] = true;
        }
        self::$timeline = $t;
    }

    /** True while the timeline still wants frames. */
    public static function isRecordingTimeline(): bool
    {
        return self::$timeline !== null && !self::$timeline['done'];
    }

    /**
     * Stops the timeline and returns it: times in nanoseconds from the moment it started. A frame still open is dropped.
     *
     * @return array{frames: list<array{start:int, end:int}>, events: list<array{frame:int, name:string, start:int, end:int, depth:int}>}
     */
    public static function stopTimeline(): array
    {
        $t = self::$timeline;
        self::$timeline = null;
        if ($t === null) {
            return ['frames' => [], 'events' => []];
        }
        if ($t['open']) {
            $last = \count($t['frames']) - 1;
            \array_pop($t['frames']);
            $t['events'] = \array_values(\array_filter($t['events'], static fn (array $e): bool => $e['frame'] !== $last));
        }

        return ['frames' => $t['frames'], 'events' => $t['events']];
    }

    /**
     * Record an externally measured duration under a section name — for costs
     * the CPU cannot bracket with begin()/end(), such as the GPU time of the
     * last completed frame (VioRenderer3D reports vio_gpu_frame_time() here as
     * `render3d.gpu`). Shows up in snapshot() / the PerfOverlay like any section.
     */
    public static function record(string $section, int $elapsedNs): void
    {
        if (self::backend() === self::BACKEND_NONE || $elapsedNs < 0) {
            return;
        }
        if (!isset(self::$sections[$section])) {
            self::$sections[$section] = [0, 0];
        }
        self::$sections[$section][0]++;
        self::$sections[$section][1] += $elapsedNs;
    }

    /**
     * Run $fn inside a begin/end pair. Returns whatever $fn returns.
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public static function section(string $name, callable $fn): mixed
    {
        if (self::backend() === self::BACKEND_NONE) {
            return $fn();
        }

        self::begin($name);
        try {
            return $fn();
        } finally {
            self::end();
        }
    }

    /**
     * Captures GC counters; call once per frame. Returns delta since previous
     * call as ['runs' => int, 'collected' => int]. First call returns zeros.
     *
     * @return array{runs:int, collected:int}
     */
    public static function gcDelta(): array
    {
        $status = \gc_status();
        $runs = $status['runs'];
        $collected = $status['collected'];

        if (self::$gcBaseline === null) {
            self::$gcBaseline = [$runs, $collected];
            return ['runs' => 0, 'collected' => 0];
        }

        $delta = [
            'runs' => $runs - self::$gcBaseline[0],
            'collected' => $collected - self::$gcBaseline[1],
        ];
        self::$gcBaseline = [$runs, $collected];
        return $delta;
    }

    /**
     * Returns accumulated per-section stats. Useful for benchmark runners
     * that want a programmatic view independent of SPX's web UI.
     *
     * @return array<string, array{calls:int, totalNs:int, avgNs:float}>
     */
    public static function snapshot(): array
    {
        $out = [];
        foreach (self::$sections as $name => [$calls, $totalNs]) {
            $out[$name] = [
                'calls' => $calls,
                'totalNs' => $totalNs,
                'avgNs' => $calls > 0 ? $totalNs / $calls : 0.0,
            ];
        }
        return $out;
    }

    /**
     * Drops all recorded sections and forgets the probed backend, so the next
     * call re-reads PHPOLYGON_PROFILE / SPX_ENABLED / PHPOLYGON_EXCIMER. Tests
     * that enable profiling via putenv() rely on that re-probe: an earlier test
     * may already have cached BACKEND_NONE.
     */
    public static function reset(): void
    {
        self::$sections = [];
        self::$stack = [];
        self::$timeline = null;
        self::$gcBaseline = null;
        self::$backend = -1;
    }

    /**
     * Starts the Excimer sampling profiler. Call once at engine start when
     * PHPOLYGON_EXCIMER=1. Output is written via stop() to a Speedscope JSON.
     */
    public static function startExcimer(float $samplingPeriodSeconds = 0.001): void
    {
        if (self::backend() !== self::BACKEND_EXCIMER || self::$excimer !== null) {
            return;
        }

        $profiler = new \ExcimerProfiler();
        $profiler->setPeriod($samplingPeriodSeconds);
        $profiler->setEventType(\EXCIMER_REAL);
        $profiler->start();
        self::$excimer = $profiler;
    }

    /**
     * Stops Excimer and writes a Speedscope-compatible JSON to $path.
     * Drop the file at https://www.speedscope.app to view a flamegraph.
     */
    public static function stopExcimer(string $path): void
    {
        if (self::$excimer === null) {
            return;
        }

        self::$excimer->stop();
        $log = self::$excimer->getLog();
        \file_put_contents($path, $log->formatCollapsed());
        self::$excimer = null;
    }

    private static function backend(): int
    {
        if (self::$backend !== -1) {
            return self::$backend;
        }

        if (\extension_loaded('spx') && \getenv('SPX_ENABLED') === '1') {
            self::$backend = self::BACKEND_SPX;
        } elseif (\extension_loaded('excimer') && \getenv('PHPOLYGON_EXCIMER') === '1') {
            self::$backend = self::BACKEND_EXCIMER;
        } elseif (\getenv('PHPOLYGON_PROFILE') === '1') {
            self::$backend = self::BACKEND_NATIVE;
        } else {
            self::$backend = self::BACKEND_NONE;
        }

        return self::$backend;
    }
}
