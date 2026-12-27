<?php

declare(strict_types=1);

namespace PHPolygon\Physics;

use PHPolygon\Geometry\MeshData;
use PHPolygon\Math\Vec3;
use PHPolygon\Runtime\Heartbeat;
use PHPolygon\Thread\AsyncJobPool;
use PHPolygon\Thread\AsyncJobResult;
use PHPolygon\Thread\AsyncJobStatus;
use PHPolygon\Thread\ParallelCapability;
use PHPolygon\Thread\WorkerCache;

/**
 * Builds collider trees in worker threads while the main thread is busy with something else – typically
 * a scene build that already knows its collider meshes long before the world exists.
 *
 * {@see add()} hands a mesh over as soon as it is known, {@see take()} collects its tree (waiting for it
 * if need be). A tree is the one {@see BVH::fromMesh()} would build on the main thread. take() answers
 * null whenever the caller has to build it itself: no threads, a failed job, a mesh registered anew since,
 * another offset.
 */
final class BvhPrebuild
{
    private const string HANDLER = 'bvh';

    private ?AsyncJobPool $pool = null;

    /** @var array<string, array{mesh: \WeakReference<MeshData>, offset: array{float, float, float}, serial: int}> added and not yet taken */
    private array $open = [];

    /** @var array<string, AsyncJobResult> */
    private array $done = [];

    private int $taken = 0;

    private int $epoch = 0;

    /** Tells the jobs of one key apart: a key added again must never get an earlier mesh's tree. */
    private int $serial = 0;

    public function __construct(private readonly int $workers = 2)
    {
    }

    /**
     * @param Vec3|null $offset added to every vertex first, for a mesh that stands somewhere else than it was modelled
     */
    public function add(string $key, MeshData $mesh, ?Vec3 $offset = null): void
    {
        if (isset($this->open[$key]) || $mesh->indices === []) {
            return;
        }
        $pool = $this->pool ?? $this->startPool();
        if ($pool === null) {
            return;
        }
        $at = self::offsetOf($offset);
        $serial = ++$this->serial;
        $pool->submit($key, $serial, $this->epoch, self::HANDLER, ['vertices' => $mesh->vertices, 'indices' => $mesh->indices, 'offset' => $at]);
        $this->open[$key] = ['mesh' => \WeakReference::create($mesh), 'offset' => $at, 'serial' => $serial];
        $this->receive();
    }

    /** The tree of an added mesh, once; null when the caller has to build it. */
    public function take(string $key, MeshData $mesh, ?Vec3 $offset = null): ?BVH
    {
        $added = $this->open[$key] ?? null;
        if ($added === null) {
            return null;
        }
        unset($this->open[$key]);
        if ($added['mesh']->get() !== $mesh || $added['offset'] !== self::offsetOf($offset)) {
            $this->pool?->cancel($key, $added['serial']);
            unset($this->done[$key]);

            return null;
        }
        $this->open[$key] = $added;
        while (!isset($this->done[$key])) {
            $this->receive();
            Heartbeat::beat();
            usleep(500);
        }
        $result = $this->done[$key];
        unset($this->done[$key], $this->open[$key]);
        if ($result->status !== AsyncJobStatus::Ok || !is_string($result->value)) {
            \PHPolygon\Engine::log("Collider prebuild of {$key} failed: " . (string) $result->error);

            return null;
        }
        $tree = unserialize($result->value, ['allowed_classes' => [BVH::class]]);
        if (!$tree instanceof BVH) {
            return null;
        }
        $this->taken++;

        return $tree;
    }

    /** How many trees came from a worker so far. */
    public function taken(): int
    {
        return $this->taken;
    }

    /** Let go of the workers and of everything not taken. */
    public function stop(): void
    {
        $this->pool?->shutdown();
        $this->pool = null;
        $this->open = [];
        $this->done = [];
    }

    /**
     * Worker side.
     *
     * @param array{vertices: array<float>, indices: array<int>, offset: array{float, float, float}} $payload
     */
    public static function job(array $payload, WorkerCache $cache): string
    {
        $vertices = $payload['vertices'];
        [$x, $y, $z] = $payload['offset'];
        if ($x !== 0.0 || $y !== 0.0 || $z !== 0.0) {
            for ($i = 0, $n = count($vertices); $i + 2 < $n; $i += 3) {
                $vertices[$i] += $x;
                $vertices[$i + 1] += $y;
                $vertices[$i + 2] += $z;
            }
        }

        return serialize(BVH::fromMesh($vertices, $payload['indices']));
    }

    private function startPool(): ?AsyncJobPool
    {
        if ($this->workers < 1 || !ParallelCapability::isAvailable()) {
            return null;
        }
        // Every job is handed out as it comes: the caller does not poll while it is busy building the world.
        $pool = new AsyncJobPool(workers: $this->workers, memoryLimit: '2G', hungAfterSeconds: 120.0, inFlightPerWorker: 4096);
        if ($pool->isInline()) {
            return null;
        }
        $pool->register(self::HANDLER, self::class . '::job');
        $this->epoch++;

        return $this->pool = $pool;
    }

    private function receive(): void
    {
        foreach ($this->pool?->collect() ?? [] as $result) {
            // A result of an earlier add() of the key is dropped.
            if (($this->open[$result->key]['serial'] ?? null) === $result->lod) {
                $this->done[$result->key] = $result;
            }
        }
    }

    /** @return array{float, float, float} */
    private static function offsetOf(?Vec3 $offset): array
    {
        return $offset === null ? [0.0, 0.0, 0.0] : [$offset->x, $offset->y, $offset->z];
    }
}
