<?php

declare(strict_types=1);

namespace PHPolygon\Streaming;

use PHPolygon\Thread\AsyncJobPool;
use PHPolygon\Thread\AsyncJobResult;

/**
 * The second streamer next to {@see CellStreamer}: finer units (the blocks inside a resident cell, the detail of a
 * building) that the game works out itself and this class builds on the same worker pool, one job per unit, without ever
 * touching the cell streamer's results.
 *
 * The cell streamer decides what to load from a focus and a ring layout. A unit streamer is told: the game calls
 * {@see setWanted()} with the units it wants right now (key => priority, optionally a variant such as a LOD), and `update()`
 * does the rest: submits what is missing and not in flight, collects the results of ITS lane (its handler name) only, installs
 * them within the frame budget, releases units that fell out of the kept set, remembers which variant of a unit is resident
 * and re-requests it when another one is wanted ("relod": the new one replaces the old when it arrives).
 *
 * It shares a pool with a cell streamer (give both the same pool, different handler names) and a {@see FrameBudget} with it,
 * and stays out of its way: jobs, floors and results are per lane ({@see AsyncJobPool::collect()}).
 *
 * Rules it keeps:
 *  - at most `maxInFlight` jobs outstanding, and at most `resultsPerFrame` results taken per update (the copy of a result out
 *    of a worker runs on the calling thread, so a frame takes few);
 *  - a result is installed only when its unit is still wanted (`wanted` or `kept`) at the epoch it was asked at and the
 *    optional `accept` closure agrees (the cell the unit belongs to may be gone);
 *  - a failed unit is not asked for again for `denyFrames` updates ({@see deny()} does the same on demand);
 *  - {@see invalidate()} raises this lane's epoch: pending jobs are cancelled, results of an older epoch never install.
 */
final class UnitStreamer
{
    private int $epoch;

    /** @var array<string, array{prio: float, variant: int}> */
    private array $wanted = [];

    /** @var array<string, true> */
    private array $kept = [];

    /** @var array<string, array{variant: int, epoch: int}> */
    private array $inflight = [];

    /** @var array<string, array{variant: int, size: int}> */
    private array $resident = [];

    /** @var array<string, int> unit key => tick until which it is not asked for again */
    private array $denied = [];

    private int $tick = 0;

    private FrameBudget $budget;

    private bool $ownsBudget;

    private InstallSteps $steps;

    /** @var \Closure(mixed): int */
    private \Closure $sizeOf;

    /** @var array<string, int> */
    public array $counters = ['submitted' => 0, 'applied' => 0, 'stale' => 0, 'failed' => 0, 'evicted' => 0, 'relod' => 0];

    /**
     * @param \Closure(string, int, int): mixed        $payload job input for (unit key, variant, epoch); must be copyable across threads
     * @param \Closure(string, int, mixed): mixed      $apply   install a result: (unit key, variant, value). May return a `\Generator`
     *                                                          to install in steps (see {@see InstallSteps}); an install that is
     *                                                          dropped before it ends gets `evict` for the half.
     * @param \Closure(string): void                   $evict   release a unit
     * @param (\Closure(string): bool)|null            $accept  whether a finished result may still be installed (null = always)
     * @param (\Closure(mixed): int)|null              $sizeOf  bytes a result costs the budget (default {@see CellStreamer::defaultSize()})
     * @param int                                      $maxInFlight    jobs outstanding at once
     * @param int                                      $resultsPerFrame results taken from the pool per update
     * @param int                                      $denyFrames     updates a failed or denied unit is left alone
     * @param FrameBudget|null                         $budget  shared with the cell streamer; null = a private one (begun by update())
     */
    public function __construct(
        private readonly AsyncJobPool $pool,
        private readonly string $handler,
        private readonly \Closure $payload,
        private readonly \Closure $apply,
        private readonly \Closure $evict,
        private readonly ?\Closure $accept = null,
        ?\Closure $sizeOf = null,
        private int $maxInFlight = 3,
        private readonly int $resultsPerFrame = 1,
        private readonly int $denyFrames = 600,
        ?FrameBudget $budget = null,
    ) {
        $this->sizeOf = $sizeOf ?? CellStreamer::defaultSize(...);
        $this->ownsBudget = $budget === null;
        $this->budget = $budget ?? new FrameBudget(2.0, 8 * 1024 * 1024);
        $this->steps = new InstallSteps();
        $this->epoch = max(1, $pool->epochFloor($handler));
    }

    /**
     * Say which units are wanted now. Units resident but neither wanted nor in $kept are released by the next update(); $kept is
     * the hysteresis (a unit just outside the wanted set is not thrown away and rebuilt when the focus wobbles).
     *
     * @param array<string, float|int|array{0: float|int, 1: int}> $wanted key => priority (lower first), or key => [priority, variant]
     * @param iterable<string>|null                                $kept   keys that stay resident although not wanted (null = only the wanted ones)
     */
    public function setWanted(array $wanted, ?iterable $kept = null): void
    {
        $next = [];
        foreach ($wanted as $key => $w) {
            $key = (string) $key;
            $next[$key] = is_array($w) ? ['prio' => (float) $w[0], 'variant' => $w[1]] : ['prio' => (float) $w, 'variant' => 0];
        }
        uasort($next, static fn (array $a, array $b): int => $a['prio'] <=> $b['prio']);
        $this->wanted = $next;
        $this->kept = [];
        foreach ($kept ?? [] as $k) {
            $this->kept[$k] = true;
        }
    }

    /**
     * One frame.
     *
     * @return array{applied: int, submitted: int, evicted: int}
     */
    public function update(): array
    {
        $this->tick++;
        if ($this->ownsBudget) {
            $this->budget->begin();
        }
        $applied = 0;
        $submitted = 0;
        $evicted = 0;

        // A shared budget that the cell streamer already used up leaves the results where they are (in the pool) until next frame.
        if ($this->budget->allows(0)) {
            foreach ($this->pool->collect($this->resultsPerFrame, $this->handler) as $r) {
                $applied += $this->take($r);
            }
        }

        $evicted += $this->release();
        $applied += $this->advanceSteps();

        $slots = $this->maxInFlight - count($this->inflight);
        // Self-heal when somebody else raised this lane's floor above the epoch: a submit below it is refused for good.
        $this->epoch = max($this->epoch, $this->pool->epochFloor($this->handler));
        foreach ($this->wanted as $key => $w) {
            if ($slots <= 0) {
                break;
            }
            $have = $this->resident[$key]['variant'] ?? null;
            $fly = $this->inflight[$key] ?? null;
            if ($this->steps->has($key) || ($have === $w['variant'] && $fly === null)
                || ($fly !== null && $fly['variant'] === $w['variant'] && $fly['epoch'] === $this->epoch)
                || ($this->denied[$key] ?? 0) > $this->tick
            ) {
                continue;
            }
            if ($fly !== null) {
                $this->pool->cancel($key, null, $this->handler);
                unset($this->inflight[$key]);
            }
            $input = ($this->payload)($key, $w['variant'], $this->epoch);
            if ($this->pool->submit($key, $w['variant'], $this->epoch, $this->handler, $input, (int) round($w['prio'] * 10))) {
                $this->inflight[$key] = ['variant' => $w['variant'], 'epoch' => $this->epoch];
                $this->counters['submitted']++;
                if ($have !== null) {
                    $this->counters['relod']++;
                }
                $submitted++;
                $slots--;
            }
        }

        return ['applied' => $applied, 'submitted' => $submitted, 'evicted' => $evicted];
    }

    /** Leave a unit alone for `$frames` updates (default `denyFrames`): the game refused it (an instance cap, say). */
    public function deny(string $key, ?int $frames = null): void
    {
        $this->denied[$key] = $this->tick + ($frames ?? $this->denyFrames);
    }

    /**
     * The game dropped a unit behind the streamer's back (its cell was evicted): forget it without calling `evict`; a stepped
     * install of it is aborted (without `evict` too: the owner is gone) and a job is cancelled.
     */
    public function forget(string $key): bool
    {
        $known = isset($this->resident[$key]) || isset($this->inflight[$key]) || $this->steps->has($key);
        if (isset($this->inflight[$key])) {
            $this->pool->cancel($key, null, $this->handler);
        }
        $this->steps->abort($key);
        unset($this->resident[$key], $this->inflight[$key], $this->denied[$key]);

        return $known;
    }

    /** Content changed: pending jobs are cancelled and results of an older epoch never install; every wanted unit is built again. */
    public function invalidate(bool $dropResident = false): void
    {
        $this->epoch = max($this->epoch + 1, $this->pool->epochFloor($this->handler));
        $this->pool->cancelOlderThan($this->epoch, $this->handler);
        $this->inflight = [];
        $this->denied = [];
        foreach ($this->steps->keys() as $key) {
            $this->steps->abort($key);
            ($this->evict)($key);
            unset($this->resident[$key]);
        }
        if ($dropResident) {
            foreach (array_keys($this->resident) as $key) {
                ($this->evict)($key);
                $this->counters['evicted']++;
            }
            $this->resident = [];
        } else {
            // Resident content keeps drawing until its replacement arrives: forget its variant so every wanted unit is asked for again.
            foreach ($this->resident as $key => $r) {
                $this->resident[$key]['variant'] = -1;
            }
        }
    }

    /** Nothing in flight or installing and every wanted unit is resident at its wanted variant (denied ones are skipped). */
    public function isSettled(): bool
    {
        if ($this->inflight !== [] || $this->steps->count() > 0) {
            return false;
        }
        foreach ($this->wanted as $key => $w) {
            if (($this->denied[$key] ?? 0) > $this->tick) {
                continue;
            }
            if (($this->resident[$key]['variant'] ?? null) !== $w['variant']) {
                return false;
            }
        }

        return true;
    }

    public function inFlight(): int
    {
        return count($this->inflight);
    }

    public function epoch(): int
    {
        return $this->epoch;
    }

    public function isResident(string $key): bool
    {
        return isset($this->resident[$key]);
    }

    /** @return array<string, int> resident unit key => variant */
    public function residentUnits(): array
    {
        return array_map(static fn (array $u): int => $u['variant'], $this->resident);
    }

    /** ESTIMATED bytes of the resident results (see {@see StreamStats}). */
    public function residentBytes(): int
    {
        $n = 0;
        foreach ($this->resident as $u) {
            $n += $u['size'];
        }

        return $n;
    }

    /** Stop the pool this streamer was given (workers are joined); only when the streamer owns the pool's life. */
    public function shutdown(): void
    {
        $this->pool->shutdown();
    }

    // ------------------------------------------------------------------

    private function take(AsyncJobResult $r): int
    {
        $key = $r->key;
        $f = $this->inflight[$key] ?? null;
        unset($this->inflight[$key]);
        if ($f === null || $f['epoch'] !== $this->epoch || $r->epoch !== $this->epoch || $f['variant'] !== $r->lod) {
            $this->counters['stale']++;

            return 0;
        }
        if (!$r->isOk()) {
            $this->counters['failed']++;
            $this->deny($key);

            return 0;
        }
        $wanted = $this->wanted[$key]['variant'] ?? null;
        if (($wanted === null && !isset($this->kept[$key])) || ($this->accept !== null && !($this->accept)($key))) {
            $this->counters['stale']++;

            return 0;
        }
        $size = ($this->sizeOf)($r->value);
        $result = ($this->apply)($key, $r->lod, $r->value);
        $this->budget->charge($size);
        if ($result instanceof \Generator) {
            $this->steps->start($key, $result, ['variant' => $r->lod, 'size' => $size]);

            return 0;
        }
        $this->resident[$key] = ['variant' => $r->lod, 'size' => $size];
        $this->counters['applied']++;

        return 1;
    }

    private function advanceSteps(): int
    {
        if ($this->steps->count() === 0) {
            return 0;
        }
        $done = 0;
        /** @var list<array{0: string, 1: array{variant: int, size: int}}> $finished */
        $finished = $this->steps->advance($this->budget)['finished'];
        foreach ($finished as [$key, $meta]) {
            $this->resident[$key] = ['variant' => $meta['variant'], 'size' => $meta['size']];
            $this->counters['applied']++;
            $done++;
        }

        return $done;
    }

    /** Release resident units that are neither wanted nor kept; cancel jobs and installs of units that fell out as well. */
    private function release(): int
    {
        $n = 0;
        foreach ($this->resident as $key => $_) {
            if (isset($this->wanted[$key]) || isset($this->kept[$key])) {
                continue;
            }
            ($this->evict)($key);
            unset($this->resident[$key]);
            $this->counters['evicted']++;
            $n++;
        }
        foreach ($this->inflight as $key => $_) {
            if (!isset($this->wanted[$key]) && !isset($this->kept[$key])) {
                $this->pool->cancel($key, null, $this->handler);
                unset($this->inflight[$key]);
            }
        }
        foreach ($this->steps->keys() as $key) {
            if (!isset($this->wanted[$key]) && !isset($this->kept[$key])) {
                $this->steps->abort($key);
                ($this->evict)($key);
                unset($this->resident[$key]);
                $this->counters['evicted']++;
                $n++;
            }
        }

        return $n;
    }
}
