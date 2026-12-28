<?php

declare(strict_types=1);

namespace PHPolygon\Tactics;

use PHPolygon\Navigation\NavGrid;
use PHPolygon\Thread\WorkerCache;

/**
 * The job handlers of {@see TacticalPlanner}. Everything that crosses a thread is arrays, numbers and strings.
 *
 * @internal
 */
final class TacticalWorker
{
    /** @param array{cache: string, grid: array{float, float, float, float, float, float, string, int}, boxes: string, boxRevision: int} $payload */
    public static function load(array $payload, WorkerCache $cache): bool
    {
        $cache->forget($payload['cache']);
        $cache->remember($payload['cache'], static fn(): array => [
            NavGrid::fromSnapshot($payload['grid']),
            SightBoxes::fromString($payload['boxes'], $payload['boxRevision']),
        ]);

        return true;
    }

    /**
     * @param array{cache: string, gridRevision: int, boxRevision: int, query: string} $payload
     */
    public static function plan(array $payload, WorkerCache $cache): string
    {
        $copy = $cache->get($payload['cache']);
        if (!is_array($copy) || !$copy[0] instanceof NavGrid || !$copy[1] instanceof SightBoxes
            || $copy[0]->revision() !== $payload['gridRevision'] || $copy[1]->revision() !== $payload['boxRevision']) {
            throw new \RuntimeException('The worker holds another state of this level.');
        }

        return self::solve($copy[0], $copy[1], $payload['query']);
    }

    /**
     * Query and answer travel serialized, on the calling thread as well, so both ways see the same values.
     *
     * @param string $query a serialized {@see TacticalQuery}
     * @return string the serialized plan, read with {@see spots()}
     */
    public static function solve(NavGrid $grid, SightBoxes $boxes, string $query): string
    {
        $query = unserialize($query);
        if (!$query instanceof TacticalQuery) {
            throw new \RuntimeException('Not a tactical query.');
        }

        return serialize(TacticalSearch::plan($grid, $boxes, $query));
    }

    /** @return array<string, TacticalSpot> */
    public static function spots(string $plan): array
    {
        $spots = [];
        $read = unserialize($plan);
        foreach (is_array($read) ? $read : [] as $key => $spot) {
            if ($spot instanceof TacticalSpot) {
                $spots[(string) $key] = $spot;
            }
        }

        return $spots;
    }
}