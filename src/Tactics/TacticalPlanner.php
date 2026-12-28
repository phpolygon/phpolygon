<?php

declare(strict_types=1);

namespace PHPolygon\Tactics;

use PHPolygon\Navigation\NavGrid;
use PHPolygon\Thread\AsyncJobPool;
use PHPolygon\Thread\AsyncJobResult;
use PHPolygon\Thread\AsyncJobStatus;
use PHPolygon\Thread\ParallelCapability;

/**
 * Plans cover, flanks, ambushes and searches for squads on worker threads, deterministic like
 * {@see \PHPolygon\Navigation\NavPathService}: an answer arrives exactly `$delayTicks` calls of {@see tick()}
 * after its {@see request()}, and tick() waits for a worker that is late.
 *
 *     $planner = new TacticalPlanner($grid, SightBoxes::fromWorld($world));
 *     $planner->start();                                  // load screen
 *
 *     // once per simulation tick
 *     foreach ($planner->tick() as $squad => $spots) { ... }   // member key => TacticalSpot
 *     if (!$planner->isPending('alpha')) {
 *         $planner->request('alpha', new TacticalQuery($members, $threats, seed: $seed));
 *     }
 *     $planner->flush();
 *
 * One squad is one job: the answer never depends on the number of workers. Without ext-parallel (or with
 * `workers: 0`) the calling thread plans: same answers, same ticks. Workers only see copies of the grid and the
 * boxes, sent again after they change; they never see the World.
 */
final class TacticalPlanner
{
    private const string LOAD = 'tactics.load';
    private const string PLAN = 'tactics.plan';

    private static int $planners = 0;

    private readonly string $cacheKey;

    /** @var list<AsyncJobPool> one pool of one worker each, so a job can be sent to a given worker */
    private array $pools = [];

    /** @var array<int, string> pool => revisions its worker holds */
    private array $sent = [];

    private int $now = 0;

    private int $nextId = 0;

    private int $nextJob = 0;

    /** @var array<array-key, int> key => id of its newest request */
    private array $latest = [];

    /** @var array<array-key, array{id: int, due: int, query: array<string, mixed>}> requests not sent off yet */
    private array $queued = [];

    /** @var array<int, array{key: array-key, due: int, pool: int}> sent off, in id order */
    private array $flying = [];

    /** @var array<int, array<string, array{string, float, float, float, list<float>|null}>> id => answer */
    private array $done = [];

    /** @var array<string, array{id: int, query: array<string, mixed>, grid: array{float, float, float, float, float, float, string, int}, boxes: string, boxRevision: int}> */
    private array $jobs = [];

    /** @var array{waits: int, waitNanoseconds: int, fallbacks: int} */
    private array $stats = ['waits' => 0, 'waitNanoseconds' => 0, 'fallbacks' => 0];

    /**
     * @param int $delayTicks ticks from request to answer, at least 1
     * @param int $workers    worker threads; -1 = as many as recommended for this machine, 0 = none
     */
    public function __construct(
        private readonly NavGrid $grid,
        private readonly SightBoxes $boxes,
        public readonly int $delayTicks = 4,
        int $workers = -1,
    ) {
        if ($delayTicks < 1) {
            throw new \InvalidArgumentException('TacticalPlanner: the delay is at least one tick.');
        }
        $this->cacheKey = 'tactics-' . ++self::$planners;
        $count = $workers < 0 ? max(1, ParallelCapability::getRecommendedThreadCount()) : $workers;
        if (!ParallelCapability::isAvailable()) {
            $count = 0;
        }
        for ($i = 0; $i < $count; $i++) {
            $pool = new AsyncJobPool(workers: 1, hungAfterSeconds: 10.0, inFlightPerWorker: PHP_INT_MAX);
            $pool->register(self::LOAD, TacticalWorker::class . '::load');
            $pool->register(self::PLAN, TacticalWorker::class . '::plan');
            $this->pools[] = $pool;
        }
    }

    /** Spawn the workers and hand them the level, waiting until they have it. For load screens. */
    public function start(): void
    {
        foreach ($this->pools as $index => $pool) {
            $this->sendLevel($index);
            foreach ($pool->drain() as $result) {
                $this->absorb($index, $result);
            }
        }
    }

    /** Ask for a squad's spots. A newer request of a key replaces the older one. */
    public function request(string $key, TacticalQuery $query): void
    {
        unset($this->queued[$key]);
        $this->latest[$key] = ++$this->nextId;
        $this->queued[$key] = ['id' => $this->nextId, 'due' => $this->now + $this->delayTicks, 'query' => $query->toArray()];
    }

    /** Forget a key: nothing asked for it so far is delivered. */
    public function cancel(string $key): void
    {
        unset($this->latest[$key], $this->queued[$key]);
    }

    public function isPending(string $key): bool
    {
        return isset($this->latest[$key]);
    }

    /** Send off what was requested since the last flush() or tick(). */
    public function flush(): void
    {
        $queued = $this->queued;
        $this->queued = [];
        foreach ($queued as $key => $request) {
            $id = $request['id'];
            $index = $this->pools === [] ? 0 : $id % count($this->pools);
            $this->flying[$id] = ['key' => $key, 'due' => $request['due'], 'pool' => $index];
            if ($this->pools === []) {
                $this->done[$id] = TacticalWorker::solve($this->grid, $this->boxes, $request['query']);
                continue;
            }
            if (($this->sent[$index] ?? null) !== $this->revisions()) {
                $this->sendLevel($index);
            }
            $job = 'plan-' . ++$this->nextJob;
            // Cheap copy-on-write references; they answer for a worker that fails.
            $this->jobs[$job] = [
                'id' => $id,
                'query' => $request['query'],
                'grid' => $this->grid->snapshot(),
                'boxes' => $this->boxes->toString(),
                'boxRevision' => $this->boxes->revision(),
            ];
            $this->pools[$index]->submit($job, 0, 0, self::PLAN, [
                'cache' => $this->cacheKey,
                'gridRevision' => $this->grid->revision(),
                'boxRevision' => $this->boxes->revision(),
                'query' => $request['query'],
            ]);
            $this->receive($index); // hands the job to the worker
        }
    }

    /**
     * Advance one simulation tick.
     *
     * @return array<array-key, array<string, TacticalSpot>> key => member => spot, for the answers that are due now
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
            if (!isset($this->done[$id])) {
                $this->await($flight['pool'], $id);
            }
            $answers[$key] = TacticalWorker::spots($this->done[$id]);
            unset($this->flying[$id], $this->done[$id], $this->latest[$key]);
        }

        return $answers;
    }

    public function isThreaded(): bool
    {
        return $this->pools !== [];
    }

    /**
     * How often and how long tick() had to wait for a late worker, and how many plans this thread made because a
     * worker failed.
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
        $this->sent = $this->latest = $this->queued = $this->flying = $this->done = $this->jobs = [];
    }

    private function revisions(): string
    {
        return $this->grid->revision() . '/' . $this->boxes->revision();
    }

    private function sendLevel(int $index): void
    {
        $this->sent[$index] = $this->revisions();
        $this->pools[$index]->submit('level-' . ++$this->nextJob, 0, 0, self::LOAD, [
            'cache' => $this->cacheKey,
            'grid' => $this->grid->snapshot(),
            'boxes' => $this->boxes->toString(),
            'boxRevision' => $this->boxes->revision(),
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
            unset($this->sent[$index]); // a replaced worker starts without the level
        }
        $job = $this->jobs[$result->key] ?? null;
        if ($job === null) {
            return;
        }
        unset($this->jobs[$result->key]);
        if (!isset($this->flying[$job['id']])) {
            return;
        }
        if ($result->status === AsyncJobStatus::Ok && is_array($result->value)) {
            /** @var array<string, array{string, float, float, float, list<float>|null}> $plan */
            $plan = $result->value;
            $this->done[$job['id']] = $plan;

            return;
        }
        $this->stats['fallbacks']++;
        $this->done[$job['id']] = TacticalWorker::solve(
            NavGrid::fromSnapshot($job['grid']),
            SightBoxes::fromString($job['boxes'], $job['boxRevision']),
            $job['query'],
        );
    }

    private function await(int $index, int $id): void
    {
        $start = hrtime(true);
        // No sleep: usleep() rounds up to the timer tick of about 15 ms on Windows.
        while (!isset($this->done[$id])) {
            $this->receive($index);
        }
        $this->stats['waits']++;
        $this->stats['waitNanoseconds'] += hrtime(true) - $start;
    }
}
