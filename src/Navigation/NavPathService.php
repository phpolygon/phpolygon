<?php

declare(strict_types=1);

namespace PHPolygon\Navigation;

use PHPolygon\Math\Vec3;
use PHPolygon\Thread\AsyncJobPool;
use PHPolygon\Thread\AsyncJobResult;
use PHPolygon\Thread\AsyncJobStatus;
use PHPolygon\Thread\ParallelCapability;

/**
 * {@see NavGrid::findPath()} on worker threads, with a simulation that stays
 * deterministic: an answer arrives exactly `$delayTicks` calls of {@see tick()}
 * after its {@see request()}, and tick() waits for a worker that is late.
 *
 *     $paths = new NavPathService($grid);       // one per grid, kept for the level
 *     $paths->start();                          // at load time: spawns the workers, sends the grid
 *
 *     // once per simulation tick
 *     foreach ($paths->tick() as $key => $path) { ... }   // null = there is no way
 *     if (!$paths->isPending($key)) {
 *         $paths->request($key, $from, $to);
 *     }
 *     $paths->flush();                          // optional: the workers start now, not at the next tick()
 *
 * A request is searched on the grid as it is when it is sent off, which is the
 * next flush() or tick(). A newer request of a key replaces the older one, whose
 * answer is never delivered: a caller that asks again every tick therefore never
 * gets an answer (see {@see isPending()}).
 *
 * Without ext-parallel (or with `workers: 0`) the searches run on the calling
 * thread at the moment they would have been sent off: same answers, same ticks.
 * Workers only see a copy of the blocked cells, sent once and again after they
 * change; they never see the World.
 */
final class NavPathService
{
    private const string LOAD = 'nav.load';
    private const string SEARCH = 'nav.search';

    private static int $services = 0;

    private readonly string $cacheKey;

    /** @var list<AsyncJobPool> one pool of one worker each, so a job can be sent to a given worker */
    private array $pools = [];

    /** @var array<int, int> pool => grid revision its worker holds */
    private array $sent = [];

    private int $now = 0;

    private int $nextId = 0;

    private int $nextBatch = 0;

    /** @var array<array-key, int> key => id of its newest request */
    private array $latest = [];

    /** @var array<array-key, array{id: int, due: int, query: list<float>}> requests not sent off yet */
    private array $queued = [];

    /** @var array<int, array{key: array-key, due: int, pool: int}> sent off, in id order */
    private array $flying = [];

    /** @var array<int, list<float>|null> id => answer as x, z, x, z, ... */
    private array $done = [];

    /** @var array<string, array{queries: array<int, list<float>>, snapshot: array{float, float, float, float, float, float, string, int}}> */
    private array $batches = [];

    /** @var array{waits: int, waitNanoseconds: int, fallbacks: int} */
    private array $stats = ['waits' => 0, 'waitNanoseconds' => 0, 'fallbacks' => 0];

    /**
     * @param int $delayTicks ticks from request to answer, at least 1. With 1 the next tick() sends off and waits.
     * @param int $workers    worker threads; -1 = as many as recommended for this machine, 0 = none
     */
    public function __construct(
        private readonly NavGrid $grid,
        public readonly int $delayTicks = 2,
        int $workers = -1,
    ) {
        if ($delayTicks < 1) {
            throw new \InvalidArgumentException('NavPathService: the delay is at least one tick.');
        }
        $this->cacheKey = 'nav-grid-' . ++self::$services;
        $count = $workers < 0 ? max(1, ParallelCapability::getRecommendedThreadCount()) : $workers;
        if (!ParallelCapability::isAvailable()) {
            $count = 0;
        }
        for ($i = 0; $i < $count; $i++) {
            $pool = new AsyncJobPool(workers: 1, hungAfterSeconds: 5.0, inFlightPerWorker: PHP_INT_MAX);
            $pool->register(self::LOAD, NavPathWorker::class . '::load');
            $pool->register(self::SEARCH, NavPathWorker::class . '::search');
            $this->pools[] = $pool;
        }
    }

    /** Spawn the workers and hand them the grid, waiting until they have it. For load screens. */
    public function start(): void
    {
        foreach ($this->pools as $index => $pool) {
            $this->sendGrid($index);
            foreach ($pool->drain() as $result) {
                $this->absorb($index, $result);
            }
        }
    }

    /** Ask for a way; the answer comes with the tick() that is `$delayTicks` away. */
    public function request(string $key, Vec3 $from, Vec3 $to, float $snap = 2.0): void
    {
        unset($this->queued[$key]); // the newest goes last, the order of the answers is the order of the questions
        $this->latest[$key] = ++$this->nextId;
        $this->queued[$key] = [
            'id' => $this->nextId,
            'due' => $this->now + $this->delayTicks,
            'query' => [$from->x, $from->z, $to->x, $to->z, $snap],
        ];
    }

    /** Forget a key: nothing asked for it so far is delivered. */
    public function cancel(string $key): void
    {
        unset($this->latest[$key], $this->queued[$key]);
    }

    /** Whether an answer for this key is still to come. */
    public function isPending(string $key): bool
    {
        return isset($this->latest[$key]);
    }

    /** Send off what was requested since the last flush() or tick(). */
    public function flush(): void
    {
        if ($this->queued === []) {
            return;
        }
        $shares = [];
        $share = 0;
        $queued = $this->queued;
        $this->queued = [];
        foreach ($queued as $key => $request) {
            $pool = $this->pools === [] ? 0 : $share++ % count($this->pools);
            $this->flying[$request['id']] = ['key' => $key, 'due' => $request['due'], 'pool' => $pool];
            $shares[$pool][$request['id']] = $request['query'];
        }
        if ($this->pools === []) {
            $this->done += NavPathWorker::solve($this->grid, $shares[0]);

            return;
        }
        foreach ($shares as $index => $queries) {
            if (($this->sent[$index] ?? null) !== $this->grid->revision()) {
                $this->sendGrid($index);
            }
            $batch = 'batch-' . ++$this->nextBatch;
            // The snapshot is a cheap copy-on-write reference; it answers for a worker that fails.
            $this->batches[$batch] = ['queries' => $queries, 'snapshot' => $this->grid->snapshot()];
            $this->pools[$index]->submit($batch, 0, 0, self::SEARCH, [
                'cache' => $this->cacheKey,
                'revision' => $this->grid->revision(),
                'queries' => $queries,
            ]);
            $this->receive($index); // hands the jobs to the worker
        }
    }

    /**
     * Advance one simulation tick.
     *
     * @return array<array-key, list<Vec3>|null> key => way, for the answers that are due now
     */
    public function tick(): array
    {
        $this->now++;
        $this->flush();
        foreach (array_keys($this->pools) as $index) {
            $this->receive($index);
        }
        $answers = [];
        foreach ($this->flying as $id => $flight) {
            if ($flight['due'] > $this->now) {
                break;
            }
            $key = $flight['key'];
            if (($this->latest[$key] ?? null) !== $id) {
                unset($this->flying[$id], $this->done[$id]);
                continue;
            }
            if (!array_key_exists($id, $this->done)) {
                $this->await($flight['pool'], $id);
            }
            $points = $this->done[$id];
            unset($this->flying[$id], $this->done[$id], $this->latest[$key]);
            $answers[$key] = $points === null ? null : $this->path($points);
        }

        return $answers;
    }

    public function isThreaded(): bool
    {
        return $this->pools !== [];
    }

    /**
     * How often and how long tick() had to wait for a late worker, and how many
     * batches this thread had to search because a worker failed.
     *
     * @return array{waits: int, waitNanoseconds: int, fallbacks: int}
     */
    public function stats(): array
    {
        return $this->stats;
    }

    /** Stop the workers. Open requests are dropped; a later request starts them again. */
    public function shutdown(): void
    {
        foreach ($this->pools as $pool) {
            $pool->shutdown();
        }
        $this->sent = $this->latest = $this->queued = $this->flying = $this->done = $this->batches = [];
    }

    private function sendGrid(int $index): void
    {
        $this->sent[$index] = $this->grid->revision();
        $this->pools[$index]->submit('grid-' . ++$this->nextBatch, 0, 0, self::LOAD, [
            'cache' => $this->cacheKey,
            'grid' => $this->grid->snapshot(),
        ]);
    }

    private function receive(int $index): void
    {
        foreach ($this->pools[$index]->collect() as $result) {
            $this->absorb($index, $result);
        }
    }

    private function absorb(int $index, AsyncJobResult $result): void
    {
        if ($result->status !== AsyncJobStatus::Ok) {
            unset($this->sent[$index]); // a replaced worker starts without the grid
        }
        $batch = $this->batches[$result->key] ?? null;
        if ($batch === null) {
            return;
        }
        unset($this->batches[$result->key]);
        if ($result->status === AsyncJobStatus::Ok && is_array($result->value)) {
            /** @var array<int, list<float>|null> $answers */
            $answers = $result->value;
            $this->keep($answers);

            return;
        }
        $this->stats['fallbacks']++;
        $this->keep(NavPathWorker::solve(NavGrid::fromSnapshot($batch['snapshot']), $batch['queries']));
    }

    /**
     * Keep what is still waited for; a late answer to a dropped request would stay for ever.
     *
     * @param array<int, list<float>|null> $answers
     */
    private function keep(array $answers): void
    {
        foreach ($answers as $id => $points) {
            if (isset($this->flying[$id])) {
                $this->done[$id] = $points;
            }
        }
    }

    private function await(int $index, int $id): void
    {
        $start = hrtime(true);
        // No sleep: usleep() rounds up to the timer tick of about 15 ms on Windows.
        // The pool gives up on a hung worker, which ends in a fallback answer.
        while (!array_key_exists($id, $this->done)) {
            $this->receive($index);
        }
        $this->stats['waits']++;
        $this->stats['waitNanoseconds'] += hrtime(true) - $start;
    }

    /**
     * @param list<float> $points
     * @return list<Vec3>
     */
    private function path(array $points): array
    {
        $path = [];
        for ($i = 0, $count = count($points); $i < $count; $i += 2) {
            $path[] = new Vec3($points[$i], $this->grid->floorY, $points[$i + 1]);
        }

        return $path;
    }
}
