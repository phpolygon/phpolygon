<?php

declare(strict_types=1);

namespace PHPolygon\Tactics;

use PHPolygon\Math\Vec3;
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
     * @param array{cache: string, gridRevision: int, boxRevision: int, query: array<string, mixed>} $payload
     * @return array<string, array{string, float, float, float, list<float>|null}>
     */
    public static function plan(array $payload, WorkerCache $cache): array
    {
        $copy = $cache->get($payload['cache']);
        if (!is_array($copy) || !$copy[0] instanceof NavGrid || !$copy[1] instanceof SightBoxes
            || $copy[0]->revision() !== $payload['gridRevision'] || $copy[1]->revision() !== $payload['boxRevision']) {
            throw new \RuntimeException('The worker holds another state of this level.');
        }

        return self::solve($copy[0], $copy[1], $payload['query']);
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, array{string, float, float, float, list<float>|null}> member => role, x, y, z, peek
     */
    public static function solve(NavGrid $grid, SightBoxes $boxes, array $query): array
    {
        $plan = [];
        foreach (TacticalSearch::plan($grid, $boxes, TacticalQuery::fromArray($query)) as $key => $spot) {
            $peek = $spot->peek;
            $plan[$key] = [
                $spot->role->value,
                $spot->position->x, $spot->position->y, $spot->position->z,
                $peek === null ? null : [$peek->x, $peek->y, $peek->z],
            ];
        }

        return $plan;
    }

    /**
     * @param array<string, array{string, float, float, float, list<float>|null}> $plan
     * @return array<string, TacticalSpot>
     */
    public static function spots(array $plan): array
    {
        $spots = [];
        foreach ($plan as $key => [$role, $x, $y, $z, $peek]) {
            $spots[$key] = new TacticalSpot(
                TacticalRole::from($role),
                new Vec3($x, $y, $z),
                $peek === null ? null : new Vec3($peek[0], $peek[1], $peek[2]),
            );
        }

        return $spots;
    }
}
