<?php

declare(strict_types=1);

namespace PHPolygon\Streaming;

use PHPolygon\Thread\AsyncJobPool;
use PHPolygon\Thread\AsyncJobResult;

/**
 * Decides which cells of a gridded world should be resident around a moving
 * focus, asks a worker pool to build the missing ones, and installs the
 * results on the main thread within a per-frame time and byte budget.
 *
 * It owns no geometry, no GPU and no game rules: what a cell IS lives in two
 * closures the game passes in - `payload` builds the job input, `apply`
 * installs a finished result (register meshes, {@see \PHPolygon\Rendering\CellInstanceBuffers::set()},
 * {@see \PHPolygon\Physics\CellColliderGrid::add()}), `evict` takes a cell
 * out again. The building itself is a handler registered on the
 * {@see AsyncJobPool} the streamer is given.
 *
 * ## What one update() does
 *
 *  1. Works out the focus cell and a look-ahead cell (the focus position
 *     pushed along the smoothed movement direction), and from them the WANTED
 *     set: every cell within `loadRadius` rings of the focus cell and within
 *     `prefetchRadius` rings of the look-ahead cell, each with the LOD of its
 *     ring ({@see CellStreamerConfig::$lodByRing}) and a priority (distance in
 *     cells, look-ahead cells plus a penalty). Recomputed only when one of the
 *     two cells changes.
 *  2. Collects finished jobs of ITS lane (the handler name). A result is kept
 *     only if it is of the current epoch and its cell is still wanted at that
 *     LOD or finer, or at least kept (inside the unload ring: a cell that just
 *     left the load ring is not abandoned, or a focus jittering over a cell
 *     border would cancel and re-request the same cells every frame); anything
 *     else is dropped and counted.
 *  3. Evicts resident cells outside `unloadRadius` rings of the focus (and of
 *     the look-ahead cell's prefetch rings), cancelling their jobs.
 *  4. Installs ready results nearest-first until the budget is spent. The first
 *     result of a frame is always installed. An `apply` that returns a
 *     `\Generator` is installed in steps ({@see InstallSteps}).
 *  5. Submits jobs for wanted cells that are neither resident (at the wanted
 *     LOD or finer, current epoch) nor already in flight, nearest first, up to
 *     `maxRequestsPerFrame` and `maxInFlight`.
 *
 * ## Pool sharing
 *
 * The lane of a job is the handler NAME it was submitted under. A streamer collects, cancels and
 * floors only its own handler's jobs ({@see AsyncJobPool::collect()} with a handler), so a second user of the
 * pool (a {@see UnitStreamer} for the detail inside a cell, a bake job of the game) keeps its results and its
 * jobs. Two streamers on one pool need two handler names. A streamer starts above the lane's epoch floor, so a
 * second streamer made on a pool whose floor was raised by the first one does not have every submit refused.
 *
 * ## Guarantees
 *
 *  - A (cell, lod, epoch) is requested at most once while it is resident or in
 *    flight. It is requested again only after the cell was evicted or forgotten, after
 *    {@see invalidate()} / {@see invalidateCell()}, or after a failure (up to `maxRetries`).
 *  - After {@see invalidate()} no result of an older epoch is ever installed; an install in steps of an older
 *    epoch is aborted (its `evict` runs) and the cell requested again.
 *  - Per frame, installed bytes stay within the byte budget except for the
 *    first install, and installing stops once the time budget is used up.
 *
 * ## Epochs
 *
 * The epoch changes when the CONTENT of cells changed (a quality setting, an
 * edited world), not when the focus moves: a teleport needs no invalidate
 * (call {@see resetTracking()} so the jump is not read as a movement direction),
 * cells that are no longer wanted simply never get installed. Resident cells of
 * an older epoch keep being drawn until their replacement is installed.
 *
 * Priorities are per cell and fixed when the wanted set is computed: nearest
 * first at cell granularity, not re-sorted every frame as the focus moves
 * inside a cell.
 */
final class CellStreamer
{
    private int $epoch;

    /** @var array<string, array{lod: int, epoch: int, cx: int, cz: int, size: int}> */
    private array $resident = [];

    /** @var array<string, array{lod: int, epoch: int, cx: int, cz: int}> */
    private array $inflight = [];

    /** @var array<string, array{lod: int, epoch: int, cx: int, cz: int, value: mixed, size: int}> */
    private array $ready = [];

    /** @var array<string, int> failed attempts per cell */
    private array $failed = [];

    /** @var array<string, true> resident cells whose content must be replaced (per-cell invalidate) */
    private array $dirty = [];

    /** @var array<string, array{cx: int, cz: int, lod: int, prio: int}> */
    private array $wanted = [];

    /** @var list<string> wanted keys, nearest first */
    private array $wantedOrder = [];

    private ?int $focusCx = null;

    private ?int $focusCz = null;

    private ?int $aheadCx = null;

    private ?int $aheadCz = null;

    private bool $hasPosition = false;

    private float $lastX = 0.0;

    private float $lastZ = 0.0;

    private float $dirX = 0.0;

    private float $dirZ = 0.0;

    private bool $hasDirection = false;

    private bool $wantedDirty = true;

    private bool $needRequest = true;

    private int $staleCarry = 0;

    /** @var list<string> */
    private array $evictedCarry = [];

    /** @var \Closure(): int */
    private \Closure $clock;

    /** @var \Closure(mixed): int */
    private \Closure $sizeOf;

    private FrameBudget $budget;

    private bool $ownsBudget;

    private InstallSteps $steps;

    private ?CellStreamerConfig $baseConfig = null;

    /** @var array{requested: int, applied: int, evicted: int, dropped: int, failed: int, bytes: int, lastNs: int, lastBytes: int} */
    private array $totals = ['requested' => 0, 'applied' => 0, 'evicted' => 0, 'dropped' => 0, 'failed' => 0, 'bytes' => 0, 'lastNs' => 0, 'lastBytes' => 0];

    /**
     * @param \Closure(int, int, int, int): mixed         $payload job input for (cx, cz, lod, epoch); must be copyable across threads
     * @param \Closure(int, int, int, mixed, int): mixed  $apply   install a result: (cx, cz, lod, value, epoch). May return a
     *                                                             `\Generator` to install in steps: every yield is a point the
     *                                                             frame budget may stop at (a yielded int is charged as bytes). The
     *                                                             cell is resident when the generator finishes; if it is dropped
     *                                                             before that, `evict` is called for the half-installed cell.
     * @param \Closure(int, int): void                    $evict   release a cell: (cx, cz)
     * @param \Closure(mixed): int|null                   $sizeOf  bytes a result costs against the upload budget (default:
     *                                                             {@see self::defaultSize()}, the summed lengths of every string
     *                                                             in the value at any nesting depth)
     * @param \Closure(): int|null                        $clock   nanoseconds (default `hrtime(true)`); tests inject a fake one
     * @param FrameBudget|null                            $budget  a budget shared with other streamers (the game calls
     *                                                             {@see FrameBudget::begin()} once per frame); null = a private one
     *                                                             made from the config, begun by every update()
     */
    public function __construct(
        private CellStreamerConfig $config,
        private readonly AsyncJobPool $pool,
        private readonly string $handler,
        private readonly \Closure $payload,
        private readonly \Closure $apply,
        private readonly \Closure $evict,
        ?\Closure $sizeOf = null,
        ?\Closure $clock = null,
        ?FrameBudget $budget = null,
    ) {
        $this->sizeOf = $sizeOf ?? self::defaultSize(...);
        $this->clock = $clock ?? static fn (): int => hrtime(true);
        $this->ownsBudget = $budget === null;
        $this->budget = $budget ?? new FrameBudget($config->frameBudgetMs, $config->uploadBudgetBytes, $this->clock);
        $this->steps = new InstallSteps();
        // Start above what the pool already refuses for this lane: a second streamer on a used pool must not be a no-op.
        $this->epoch = max(1, $pool->epochFloor($handler));
    }

    public static function key(int $cx, int $cz): string
    {
        return $cx . ':' . $cz;
    }

    /**
     * Default upload cost of a result: its length when it is a string, the summed lengths of every string in it when it is an
     * array (at any nesting depth: a bake package is arrays of arrays of strings), 0 for anything else.
     */
    public static function defaultSize(mixed $value): int
    {
        if (is_string($value)) {
            return strlen($value);
        }
        $n = 0;
        if (is_array($value)) {
            foreach ($value as $part) {
                if (is_string($part)) {
                    $n += strlen($part);
                } elseif (is_array($part)) {
                    $n += self::defaultSize($part);
                }
            }
        }

        return $n;
    }

    /**
     * Run one frame of streaming around the focus at world position ($x, $z).
     */
    public function update(float $x, float $z): StreamFrame
    {
        $clock = $this->clock;
        $t0 = $clock();
        if ($this->ownsBudget) {
            $this->budget->begin();
        }
        $stale = $this->staleCarry;
        $this->staleCarry = 0;
        $failed = 0;
        $evicted = $this->evictedCarry;
        $this->evictedCarry = [];

        $this->track($x, $z);

        foreach ($this->pool->collect(PHP_INT_MAX, $this->handler) as $result) {
            $outcome = $this->take($result);
            if ($outcome === 'stale') {
                $stale++;
            } elseif ($outcome === 'failed') {
                $failed++;
            }
        }

        // Cells the focus has moved clear of: their pending work is moot. Cells that merely left the
        // load ring (still inside the unload ring) keep theirs, or a focus jittering over a cell border
        // would cancel and re-request the same cells every frame.
        foreach ($this->inflight as $key => $job) {
            if (!$this->kept($job['cx'], $job['cz'])) {
                $this->pool->cancel($key, null, $this->handler);
                unset($this->inflight[$key]);
                $this->needRequest = true;
            }
        }
        foreach ($this->ready as $key => $item) {
            if (!$this->kept($item['cx'], $item['cz'])) {
                unset($this->ready[$key]);
                $stale++;
                $this->needRequest = true;
            }
        }
        foreach ($this->steps->keys() as $key) {
            /** @var array{lod: int, epoch: int, cx: int, cz: int, size: int}|null $meta */
            $meta = $this->steps->meta($key);
            if ($meta !== null && !$this->kept($meta['cx'], $meta['cz'])) {
                $this->abortInstall($key);
                $evicted[] = $key;
            }
        }

        array_push($evicted, ...$this->evictFar());

        [$applied, $appliedBytes, $droppedAtApply, $stepsRun] = $this->install();
        $stale += $droppedAtApply;

        $requested = $this->request();

        $this->totals['requested'] += count($requested);
        $this->totals['applied'] += count($applied);
        $this->totals['evicted'] += count($evicted);
        $this->totals['dropped'] += $stale;
        $this->totals['failed'] += $failed;
        $this->totals['bytes'] += $appliedBytes;
        $this->totals['lastNs'] = $clock() - $t0;
        $this->totals['lastBytes'] = $appliedBytes;

        return new StreamFrame(
            $this->epoch,
            $requested,
            $applied,
            $evicted,
            $stale,
            $failed,
            $appliedBytes,
            $clock() - $t0,
            count($this->inflight) + count($this->ready) + $this->steps->count(),
            $stepsRun,
        );
    }

    /**
     * The content of cells changed: results of every older epoch are void.
     * Pending jobs are cancelled, finished-but-uninstalled results are dropped,
     * installs in steps are aborted, and every wanted cell is requested again at
     * the new epoch. Resident cells stay (and keep drawing) until their replacement
     * is installed, unless $dropResident evicts them at once - the evictions are
     * reported by the next update().
     */
    public function invalidate(bool $dropResident = false): void
    {
        $this->epoch = max($this->epoch + 1, $this->pool->epochFloor($this->handler));
        $this->pool->cancelOlderThan($this->epoch, $this->handler);
        $this->inflight = [];
        $this->staleCarry += count($this->ready);
        $this->ready = [];
        $this->failed = [];
        $this->dirty = [];
        foreach ($this->steps->keys() as $key) {
            $this->abortInstall($key);
            $this->evictedCarry[] = $key;
        }
        if ($dropResident) {
            foreach ($this->resident as $key => $cell) {
                ($this->evict)($cell['cx'], $cell['cz']);
                $this->evictedCarry[] = $key;
            }
            $this->resident = [];
        }
        $this->needRequest = true;
    }

    /**
     * One cell's content changed (an edit in that cell): replace it at the CURRENT epoch without touching the rest. Its job is
     * cancelled and asked for again, a finished-but-uninstalled result is dropped, an install in steps is aborted. The resident
     * content keeps drawing until the new result installs, unless $dropResident evicts it at once.
     *
     * @return bool whether the streamer knew the cell
     */
    public function invalidateCell(int $cx, int $cz, bool $dropResident = false): bool
    {
        $key = self::key($cx, $cz);
        $known = $this->dropPending($key);
        if (isset($this->resident[$key])) {
            $known = true;
            if ($dropResident) {
                ($this->evict)($cx, $cz);
                unset($this->resident[$key]);
                $this->evictedCarry[] = $key;
            } else {
                $this->dirty[$key] = true;
            }
        }
        unset($this->failed[$key]);
        $this->needRequest = true;

        return $known;
    }

    /**
     * Forget a cell as if it had never been loaded: its job is cancelled, a result dropped, an install aborted, the resident
     * content evicted (the `evict` closure runs) and its failure count cleared. It is requested again if it is still wanted.
     * For a cell the game removed or rebuilt behind the streamer's back.
     *
     * @return bool whether the streamer knew the cell
     */
    public function forget(int $cx, int $cz): bool
    {
        $key = self::key($cx, $cz);
        $known = $this->dropPending($key);
        if (isset($this->resident[$key])) {
            $known = true;
            ($this->evict)($cx, $cz);
            unset($this->resident[$key]);
            $this->evictedCarry[] = $key;
        }
        unset($this->failed[$key], $this->dirty[$key]);
        $this->needRequest = true;

        return $known;
    }

    /**
     * Evict every resident cell (a scene change); keeps the epoch.
     *
     * @return list<string> the evicted keys
     */
    public function clear(): array
    {
        $out = [];
        foreach ($this->steps->keys() as $key) {
            $this->abortInstall($key);
            $out[] = $key;
        }
        foreach ($this->resident as $key => $cell) {
            ($this->evict)($cell['cx'], $cell['cz']);
            $out[] = $key;
        }
        $this->resident = [];
        $this->dirty = [];
        foreach (array_keys($this->inflight) as $key) {
            $this->pool->cancel($key, null, $this->handler);
        }
        $this->inflight = [];
        $this->ready = [];
        $this->needRequest = true;

        return $out;
    }

    /**
     * Forget where the focus was and which way it moved. Call it after a teleport (a respawn, a scene jump): otherwise the
     * jump is read as a movement direction and the look-ahead cell points across the map. The next update() works out the
     * wanted set around the new position without a look-ahead; cells far from it are cancelled and evicted by the normal rules.
     */
    public function resetTracking(): void
    {
        $this->hasPosition = false;
        $this->hasDirection = false;
        $this->dirX = 0.0;
        $this->dirZ = 0.0;
        $this->focusCx = null;
        $this->focusCz = null;
        $this->aheadCx = null;
        $this->aheadCz = null;
        $this->wantedDirty = true;
        $this->needRequest = true;
    }

    /**
     * Change the tuning at run time (a quality setting, a memory warning) without reloading anything: the wanted set is
     * recomputed, cells beyond the new unload ring are evicted by the next update(), jobs that fell out are cancelled, cells
     * inside the new load ring are requested, and a finer LOD asked for upgrades a resident cell in place. A coarser LOD
     * leaves a resident cell as it is (it is evicted when it leaves the ring). Nothing is invalidated and the epoch stays.
     * `cellSize`, the origin and the grid extent cannot change: build a new streamer for that.
     *
     * @return list<string> names of the settings that changed (empty when nothing did)
     * @throws \InvalidArgumentException when the new config moves the cell grid
     */
    public function reconfigure(CellStreamerConfig $config): array
    {
        $old = $this->config;
        if ($config->cellSize !== $old->cellSize || $config->originX !== $old->originX || $config->originZ !== $old->originZ
            || $config->gridWidth !== $old->gridWidth || $config->gridHeight !== $old->gridHeight
        ) {
            throw new \InvalidArgumentException('CellStreamer::reconfigure(): cell size, origin and grid extent cannot change at run time.');
        }
        $changed = $old->diff($config);
        if ($changed === []) {
            return [];
        }
        $this->config = $config;
        if ($this->ownsBudget) {
            $this->budget->setLimits($config->frameBudgetMs, $config->uploadBudgetBytes);
        }
        $this->wantedDirty = true;
        $this->needRequest = true;
        // A retry limit that grew gives cells that were given up on another chance.
        if (in_array('maxRetries', $changed, true) && $config->maxRetries > $old->maxRetries) {
            $this->failed = [];
        }

        return $changed;
    }

    /** The tuning in force. */
    public function config(): CellStreamerConfig
    {
        return $this->config;
    }

    /**
     * Drop `$rings` rings of load radius (and of the unload radius with it) without a reload: the outer cells are evicted
     * as the focus keeps moving, nothing near is touched. The radius does not go below 0. {@see restoreRadius()} undoes it.
     *
     * @return bool whether the radius changed
     */
    public function degrade(int $rings = 1): bool
    {
        $current = $this->config;
        $target = max(0, $current->loadRadius - max(1, $rings));
        if ($target === $current->loadRadius) {
            return false;
        }
        $this->baseConfig ??= $current;
        $this->reconfigure($current->with(loadRadius: $target));

        return true;
    }

    /** Go back to the radii in force before the first {@see degrade()}. @return bool whether anything was restored */
    public function restoreRadius(): bool
    {
        if ($this->baseConfig === null) {
            return false;
        }
        $base = $this->baseConfig;
        $this->baseConfig = null;
        $this->reconfigure($this->config->with(loadRadius: $base->loadRadius, unloadRadius: $base->unloadRadius));

        return true;
    }

    public function epoch(): int
    {
        return $this->epoch;
    }

    /** @return array<string, int> resident cell key => LOD */
    public function residentCells(): array
    {
        return array_map(static fn (array $c): int => $c['lod'], $this->resident);
    }

    /** @return array<string, int> wanted cell key => LOD */
    public function wantedCells(): array
    {
        return array_map(static fn (array $c): int => $c['lod'], $this->wanted);
    }

    public function isResident(int $cx, int $cz): bool
    {
        return isset($this->resident[self::key($cx, $cz)]);
    }

    public function isInstalling(int $cx, int $cz): bool
    {
        return $this->steps->has(self::key($cx, $cz));
    }

    /** ESTIMATED bytes of the resident results (see {@see StreamStats}). */
    public function residentBytes(): int
    {
        $n = 0;
        foreach ($this->resident as $c) {
            $n += $c['size'];
        }

        return $n;
    }

    /** A snapshot for a HUD or a log. */
    public function stats(): StreamStats
    {
        return new StreamStats(
            $this->epoch,
            count($this->wanted),
            count($this->resident),
            $this->residentBytes(),
            count($this->inflight),
            count($this->ready),
            $this->steps->count(),
            $this->totals['requested'],
            $this->totals['applied'],
            $this->totals['evicted'],
            $this->totals['dropped'],
            $this->totals['failed'],
            $this->totals['bytes'],
            $this->totals['lastNs'],
            $this->totals['lastBytes'],
        );
    }

    /** Whether every wanted cell is resident at its wanted LOD and nothing is in flight. */
    public function isSettled(): bool
    {
        if ($this->inflight !== [] || $this->ready !== [] || $this->steps->count() > 0) {
            return false;
        }
        foreach ($this->wanted as $key => $w) {
            $r = $this->resident[$key] ?? null;
            if ($r === null || $r['lod'] > $w['lod'] || $r['epoch'] !== $this->epoch || isset($this->dirty[$key])) {
                return false;
            }
        }

        return true;
    }

    // ------------------------------------------------------------------

    /** Cancel a cell's job, drop its finished result, abort its stepped install (evicting the half). @return bool whether anything was pending */
    private function dropPending(string $key): bool
    {
        $known = false;
        if (isset($this->inflight[$key])) {
            $this->pool->cancel($key, null, $this->handler);
            unset($this->inflight[$key]);
            $known = true;
        }
        if (isset($this->ready[$key])) {
            unset($this->ready[$key]);
            $this->staleCarry++;
            $known = true;
        }
        if ($this->steps->has($key)) {
            $this->abortInstall($key);
            $this->evictedCarry[] = $key;
            $known = true;
        }

        return $known;
    }

    /** Drop a stepped install that has not finished: the generator is destroyed and `evict` removes what it had installed. */
    private function abortInstall(string $key): void
    {
        /** @var array{lod: int, epoch: int, cx: int, cz: int, size: int}|null $meta */
        $meta = $this->steps->meta($key);
        $this->steps->abort($key);
        if ($meta !== null) {
            ($this->evict)($meta['cx'], $meta['cz']);
        }
        unset($this->resident[$key], $this->dirty[$key]);
        $this->needRequest = true;
    }

    private function track(float $x, float $z): void
    {
        $cs = $this->config->cellSize;
        if ($this->hasPosition) {
            $dx = $x - $this->lastX;
            $dz = $z - $this->lastZ;
            $len = sqrt($dx * $dx + $dz * $dz);
            if ($len > 1e-9) {
                $nx = $dx / $len;
                $nz = $dz / $len;
                if ($this->hasDirection) {
                    // Smoothed, so a jittering focus does not flip the look-ahead cell every frame.
                    $mx = 0.7 * $this->dirX + 0.3 * $nx;
                    $mz = 0.7 * $this->dirZ + 0.3 * $nz;
                    $ml = sqrt($mx * $mx + $mz * $mz);
                    if ($ml > 1e-9) {
                        $nx = $mx / $ml;
                        $nz = $mz / $ml;
                    }
                }
                $this->dirX = $nx;
                $this->dirZ = $nz;
                $this->hasDirection = true;
            }
        }
        $this->lastX = $x;
        $this->lastZ = $z;
        $this->hasPosition = true;

        $cx = (int) floor(($x - $this->config->originX) / $cs);
        $cz = (int) floor(($z - $this->config->originZ) / $cs);
        $ax = $az = null;
        if ($this->config->prefetchRadius > 0 && $this->hasDirection) {
            $reach = $this->config->prefetchDistance * $cs;
            $ax = (int) floor(($x + $this->dirX * $reach - $this->config->originX) / $cs);
            $az = (int) floor(($z + $this->dirZ * $reach - $this->config->originZ) / $cs);
        }

        if ($this->wantedDirty || $cx !== $this->focusCx || $cz !== $this->focusCz || $ax !== $this->aheadCx || $az !== $this->aheadCz) {
            $this->focusCx = $cx;
            $this->focusCz = $cz;
            $this->aheadCx = $ax;
            $this->aheadCz = $az;
            $this->computeWanted($x, $z);
            $this->wantedDirty = false;
            $this->needRequest = true;
        }
    }

    private function computeWanted(float $x, float $z): void
    {
        $cfg = $this->config;
        $cs = $cfg->cellSize;
        $fx = $this->focusCx ?? 0;
        $fz = $this->focusCz ?? 0;
        $wanted = [];

        $consider = function (int $cx, int $cz, float $dist) use (&$wanted, $fx, $fz, $cfg): void {
            if (($cfg->gridWidth !== null && ($cx < 0 || $cx >= $cfg->gridWidth))
                || ($cfg->gridHeight !== null && ($cz < 0 || $cz >= $cfg->gridHeight))
            ) {
                return;
            }
            $key = self::key($cx, $cz);
            $prio = (int) round($dist * 100.0);
            if (isset($wanted[$key]) && $wanted[$key]['prio'] <= $prio) {
                return;
            }
            $ring = max(abs($cx - $fx), abs($cz - $fz));
            $wanted[$key] = ['cx' => $cx, 'cz' => $cz, 'lod' => $cfg->lodForRing($ring), 'prio' => $prio];
        };

        $px = ($x - $cfg->originX) / $cs;
        $pz = ($z - $cfg->originZ) / $cs;
        $r = $cfg->loadRadius;
        for ($dz = -$r; $dz <= $r; $dz++) {
            for ($dx = -$r; $dx <= $r; $dx++) {
                $cx = $fx + $dx;
                $cz = $fz + $dz;
                $consider($cx, $cz, sqrt(($cx + 0.5 - $px) ** 2 + ($cz + 0.5 - $pz) ** 2));
            }
        }

        if ($this->aheadCx !== null && $this->aheadCz !== null) {
            $reach = $cfg->prefetchDistance * $cs;
            $qx = $px + $this->dirX * $reach / $cs;
            $qz = $pz + $this->dirZ * $reach / $cs;
            $p = $cfg->prefetchRadius;
            for ($dz = -$p; $dz <= $p; $dz++) {
                for ($dx = -$p; $dx <= $p; $dx++) {
                    $cx = $this->aheadCx + $dx;
                    $cz = $this->aheadCz + $dz;
                    $consider($cx, $cz, sqrt(($cx + 0.5 - $qx) ** 2 + ($cz + 0.5 - $qz) ** 2) + $cfg->prefetchPenalty);
                }
            }
        }

        uasort($wanted, static fn (array $a, array $b): int => [$a['prio'], $a['cx'], $a['cz']] <=> [$b['prio'], $b['cx'], $b['cz']]);
        $this->wanted = $wanted;
        $this->wantedOrder = array_keys($wanted);
    }

    /** @return 'kept'|'stale'|'failed' */
    private function take(AsyncJobResult $r): string
    {
        $key = $r->key;
        $flight = $this->inflight[$key] ?? null;
        if ($flight === null || $flight['lod'] !== $r->lod || $flight['epoch'] !== $r->epoch) {
            // Replaced or cancelled after the result was already on its way.
            return 'stale';
        }
        unset($this->inflight[$key]);
        $this->needRequest = true;

        if (!$r->isOk()) {
            $this->failed[$key] = ($this->failed[$key] ?? 0) + 1;

            return 'failed';
        }
        if (!$this->acceptable($key, $r->lod, $r->epoch, $flight['cx'], $flight['cz'])) {
            return 'stale';
        }
        $this->ready[$key] = [
            'lod' => $r->lod,
            'epoch' => $r->epoch,
            'cx' => $flight['cx'],
            'cz' => $flight['cz'],
            'value' => $r->value,
            'size' => ($this->sizeOf)($r->value),
        ];

        return 'kept';
    }

    /**
     * Whether a finished result is still worth installing: current epoch, and either
     * its cell is wanted at this LOD or finer, or it is merely kept (inside the unload ring).
     */
    private function acceptable(string $key, int $lod, int $epoch, int $cx, int $cz): bool
    {
        if ($epoch !== $this->epoch) {
            return false;
        }
        $w = $this->wanted[$key] ?? null;

        return $w !== null ? $lod <= $w['lod'] : $this->kept($cx, $cz);
    }

    /** Inside the unload ring of the focus, or inside a prefetch ring of the look-ahead cell. */
    private function kept(int $cx, int $cz): bool
    {
        if (max(abs($cx - ($this->focusCx ?? 0)), abs($cz - ($this->focusCz ?? 0))) <= $this->config->unloadRadius) {
            return true;
        }

        return $this->aheadCx !== null && $this->aheadCz !== null
            && max(abs($cx - $this->aheadCx), abs($cz - $this->aheadCz)) <= $this->config->prefetchRadius;
    }

    /** @return list<string> */
    private function evictFar(): array
    {
        $out = [];
        foreach ($this->resident as $key => $c) {
            if ($this->kept($c['cx'], $c['cz'])) {
                continue;
            }
            ($this->evict)($c['cx'], $c['cz']);
            unset($this->resident[$key], $this->dirty[$key]);
            $out[] = $key;
            $this->needRequest = true;
        }

        return $out;
    }

    /**
     * @return array{0: list<array{0: string, 1: int}>, 1: int, 2: int, 3: int} applied, bytes, dropped, generator steps run
     */
    private function install(): array
    {
        $applied = [];
        $bytes = 0;
        $dropped = 0;
        $budget = $this->budget;
        if ($this->ready !== []) {
            // Wanted cells nearest first, then the ones that are only kept (they left the load ring but arrived anyway).
            $order = [];
            foreach ($this->wantedOrder as $key) {
                if (isset($this->ready[$key])) {
                    $order[] = $key;
                }
            }
            foreach (array_keys($this->ready) as $key) {
                if (!isset($this->wanted[$key])) {
                    $order[] = $key;
                }
            }
            foreach ($order as $key) {
                $item = $this->ready[$key];
                if (!$this->acceptable($key, $item['lod'], $item['epoch'], $item['cx'], $item['cz'])) {
                    unset($this->ready[$key]);
                    $dropped++;
                    continue;
                }
                if (!$budget->allows($item['size'])) {
                    break;
                }
                unset($this->ready[$key]);
                $result = ($this->apply)($item['cx'], $item['cz'], $item['lod'], $item['value'], $item['epoch']);
                $budget->charge($item['size']);
                $bytes += $item['size'];
                $this->needRequest = true;
                if ($result instanceof \Generator) {
                    $this->steps->start($key, $result, $item);
                    continue;
                }
                $this->markResident($key, $item);
                $applied[] = [$key, $item['lod']];
            }
        }

        $stepsRun = 0;
        if ($this->steps->count() > 0) {
            $run = $this->steps->advance($budget);
            $stepsRun = $run['steps'];
            $bytes += $run['bytes'];
            /** @var list<array{0: string, 1: array{lod: int, epoch: int, cx: int, cz: int, size: int}}> $finished */
            $finished = $run['finished'];
            foreach ($finished as [$key, $item]) {
                $this->markResident($key, $item);
                $applied[] = [$key, $item['lod']];
            }
            $this->needRequest = true;
        }

        return [$applied, $bytes, $dropped, $stepsRun];
    }

    /** @param array{lod: int, epoch: int, cx: int, cz: int, size?: int} $item */
    private function markResident(string $key, array $item): void
    {
        $this->resident[$key] = ['lod' => $item['lod'], 'epoch' => $item['epoch'], 'cx' => $item['cx'], 'cz' => $item['cz'], 'size' => $item['size'] ?? 0];
        unset($this->failed[$key], $this->dirty[$key]);
    }

    /** @return list<array{0: string, 1: int}> */
    private function request(): array
    {
        if (!$this->needRequest) {
            return [];
        }
        $cfg = $this->config;
        // Self-heal: something raised this lane's floor above the epoch (another user cancelled it, a pool shared with an
        // older streamer): a submit below the floor is refused for good.
        $floor = $this->pool->epochFloor($this->handler);
        if ($this->epoch < $floor) {
            $this->epoch = $floor;
        }
        $slots = min($cfg->maxRequestsPerFrame, $cfg->maxInFlight - count($this->inflight) - count($this->ready) - $this->steps->count());
        $out = [];
        $leftover = false;
        foreach ($this->wantedOrder as $key) {
            $w = $this->wanted[$key];
            $res = $this->resident[$key] ?? null;
            if ($res !== null && $res['epoch'] === $this->epoch && $res['lod'] <= $w['lod'] && !isset($this->dirty[$key])) {
                continue;
            }
            /** @var array{lod: int, epoch: int, cx: int, cz: int, size: int}|null $inst */
            $inst = $this->steps->meta($key);
            if ($inst !== null && $inst['epoch'] === $this->epoch && $inst['lod'] <= $w['lod']) {
                continue;
            }
            $fly = $this->inflight[$key] ?? null;
            if ($fly !== null && $fly['epoch'] === $this->epoch && $fly['lod'] <= $w['lod']) {
                continue;
            }
            $rdy = $this->ready[$key] ?? null;
            if ($rdy !== null && $rdy['lod'] <= $w['lod']) {
                continue;
            }
            if (($this->failed[$key] ?? 0) > $cfg->maxRetries) {
                continue;
            }
            if ($slots <= 0) {
                $leftover = true;
                break;
            }
            if ($fly !== null) {
                // In flight but coarser than wanted now: replace it.
                $this->pool->cancel($key, null, $this->handler);
                unset($this->inflight[$key]);
            }
            $input = ($this->payload)($w['cx'], $w['cz'], $w['lod'], $this->epoch);
            if ($this->pool->submit($key, $w['lod'], $this->epoch, $this->handler, $input, $w['prio'])) {
                $this->inflight[$key] = ['lod' => $w['lod'], 'epoch' => $this->epoch, 'cx' => $w['cx'], 'cz' => $w['cz']];
                $out[] = [$key, $w['lod']];
                $slots--;
            } else {
                // Refused (a duplicate whose twin is still being cancelled): ask again next frame, not never.
                $leftover = true;
            }
        }
        $this->needRequest = $leftover;

        return $out;
    }
}
