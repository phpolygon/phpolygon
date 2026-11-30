<?php

declare(strict_types=1);

namespace PHPolygon\Streaming;

/**
 * Installs that run in steps: an `apply` closure that returns a `\Generator` instead of finishing at once. Every `yield` is a
 * point at which the streamer may stop for the frame (register the meshes, yield, register the instance buffers, yield,
 * build the collider index, yield ...), so a result that costs 12 ms installs as six 2 ms slices over several frames instead
 * of one hitch. A yielded int is taken as the bytes the slice just installed and charged to the byte budget.
 *
 * One step is one run of the generator up to its next `yield` (or its end). The first step of a frame always runs
 * (progress is guaranteed); further steps run while the {@see FrameBudget} has time. A generator that has not finished is
 * partially installed: whoever drops it ({@see abort()}) must also release what it installed, which is what the
 * streamer's `evict` closure is for.
 *
 * @internal used by {@see CellStreamer} and {@see UnitStreamer}
 */
final class InstallSteps
{
    /** @var array<string, array{gen: \Generator<mixed, mixed, mixed, mixed>, meta: mixed, started: bool}> */
    private array $running = [];

    /** @param \Generator<mixed, mixed, mixed, mixed> $generator */
    public function start(string $key, \Generator $generator, mixed $meta): void
    {
        $this->running[$key] = ['gen' => $generator, 'meta' => $meta, 'started' => false];
    }

    public function has(string $key): bool
    {
        return isset($this->running[$key]);
    }

    public function count(): int
    {
        return count($this->running);
    }

    /** @return mixed the meta given to {@see start()}, null when not running */
    public function meta(string $key): mixed
    {
        return $this->running[$key]['meta'] ?? null;
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->running);
    }

    /** Drop an unfinished install (its `finally` blocks run when the generator is destroyed). */
    public function abort(string $key): bool
    {
        if (!isset($this->running[$key])) {
            return false;
        }
        unset($this->running[$key]);

        return true;
    }

    /**
     * Run steps, oldest install first, until the time budget is up (the first step of the frame always runs).
     *
     * @return array{finished: list<array{0: string, 1: mixed}>, steps: int, bytes: int} finished (key, meta), steps run, bytes yielded
     */
    public function advance(FrameBudget $budget): array
    {
        $finished = [];
        $steps = 0;
        $bytes = 0;
        foreach (array_keys($this->running) as $key) {
            $entry = $this->running[$key];
            $gen = $entry['gen'];
            while (true) {
                if ($steps > 0 && $budget->timeIsUp()) {
                    break 2;
                }
                if ($entry['started']) {
                    $gen->next();
                } else {
                    $gen->current();
                    $entry['started'] = true;
                    $this->running[$key]['started'] = true;
                }
                $steps++;
                if (!$gen->valid()) {
                    unset($this->running[$key]);
                    $finished[] = [$key, $entry['meta']];
                    break;
                }
                $yielded = $gen->current();
                if (is_int($yielded) && $yielded > 0) {
                    $bytes += $yielded;
                    $budget->charge($yielded);
                }
            }
        }

        return ['finished' => $finished, 'steps' => $steps, 'bytes' => $bytes];
    }
}
