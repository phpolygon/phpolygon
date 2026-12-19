<?php

declare(strict_types=1);

namespace PHPolygon\Navigation;

use PHPolygon\Math\Vec3;
use PHPolygon\Thread\WorkerCache;

/**
 * The job handlers of {@see NavPathService}. Everything that crosses a thread is
 * arrays, numbers and strings.
 *
 * @internal
 */
final class NavPathWorker
{
    /** @param array{cache: string, grid: array{float, float, float, float, float, float, string, int}} $payload */
    public static function load(array $payload, WorkerCache $cache): bool
    {
        $cache->forget($payload['cache']);
        $cache->remember($payload['cache'], static fn(): NavGrid => NavGrid::fromSnapshot($payload['grid']));

        return true;
    }

    /**
     * @param array{cache: string, revision: int, queries: array<int, list<float>>} $payload
     * @return array<int, list<float>|null>
     */
    public static function search(array $payload, WorkerCache $cache): array
    {
        $grid = $cache->get($payload['cache']);
        if (!$grid instanceof NavGrid || $grid->revision() !== $payload['revision']) {
            throw new \RuntimeException('The worker holds another state of this grid.');
        }

        return self::solve($grid, $payload['queries']);
    }

    /**
     * @param array<int, list<float>> $queries id => from x, from z, to x, to z, snap
     * @return array<int, list<float>|null> id => way as x, z, x, z, ...
     */
    public static function solve(NavGrid $grid, array $queries): array
    {
        $answers = [];
        foreach ($queries as $id => [$fromX, $fromZ, $toX, $toZ, $snap]) {
            $path = $grid->findPath(new Vec3($fromX, 0.0, $fromZ), new Vec3($toX, 0.0, $toZ), $snap);
            if ($path === null) {
                $answers[$id] = null;
                continue;
            }
            $points = [];
            foreach ($path as $point) {
                $points[] = $point->x;
                $points[] = $point->z;
            }
            $answers[$id] = $points;
        }

        return $answers;
    }
}
