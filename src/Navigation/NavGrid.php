<?php

declare(strict_types=1);

namespace PHPolygon\Navigation;

use PHPolygon\Component\BoxCollider3D;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;

/**
 * Walkability grid on one floor level, with A* and line-of-walk smoothing.
 *
 * A small alternative to a navigation mesh for flat maps built from boxes: cells
 * are blocked by obstacles grown by the agent radius, so a returned path keeps
 * its distance from walls. The waypoints feed
 * {@see \PHPolygon\Component\NavMeshAgent::followPath()}. Building and searching
 * are deterministic. No slopes, no overlapping floors.
 */
final class NavGrid
{
    /** @var array<int, true> blocked cell indices */
    private array $blocked = [];

    public readonly int $columns;
    public readonly int $rows;

    public function __construct(
        public readonly float $minX,
        public readonly float $minZ,
        float $maxX,
        float $maxZ,
        public readonly float $cellSize = 0.5,
        public readonly float $floorY = 0.0,
    ) {
        if ($cellSize <= 0.0 || $maxX <= $minX || $maxZ <= $minZ) {
            throw new \InvalidArgumentException('A navigation grid needs a positive cell size and area.');
        }
        $this->columns = (int) ceil(($maxX - $minX) / $cellSize);
        $this->rows = (int) ceil(($maxZ - $minZ) / $cellSize);
    }

    /**
     * Block every cell covered by a solid {@see BoxCollider3D} that stands in the
     * agent's way: higher than a step above the floor and lower than the agent's
     * head. Turned boxes block their world-space bounding rectangle.
     */
    public function blockColliders(World $world, float $agentRadius = 0.4, float $stepHeight = 0.3, float $agentHeight = 1.8): void
    {
        foreach ($world->query(BoxCollider3D::class, Transform3D::class) as $entity) {
            $box = $entity->get(BoxCollider3D::class);
            if ($box->isTrigger) {
                continue;
            }
            $matrix = $entity->get(Transform3D::class)->getWorldMatrix();
            $xs = $ys = $zs = [];
            foreach ([-0.5, 0.5] as $x) {
                foreach ([-0.5, 0.5] as $y) {
                    foreach ([-0.5, 0.5] as $z) {
                        $corner = $matrix->transformPoint(new Vec3(
                            $box->offset->x + $x * $box->size->x,
                            $box->offset->y + $y * $box->size->y,
                            $box->offset->z + $z * $box->size->z,
                        ));
                        $xs[] = $corner->x;
                        $ys[] = $corner->y;
                        $zs[] = $corner->z;
                    }
                }
            }
            if (max($ys) <= $this->floorY + $stepHeight || min($ys) >= $this->floorY + $agentHeight) {
                continue;
            }
            $this->blockArea(
                min($xs) - $agentRadius,
                min($zs) - $agentRadius,
                max($xs) + $agentRadius,
                max($zs) + $agentRadius,
            );
        }
    }

    /** Block every cell whose centre lies in the rectangle. */
    public function blockArea(float $minX, float $minZ, float $maxX, float $maxZ): void
    {
        $firstColumn = max(0, (int) ceil(($minX - $this->minX) / $this->cellSize - 0.5));
        $lastColumn = min($this->columns - 1, (int) floor(($maxX - $this->minX) / $this->cellSize - 0.5));
        $firstRow = max(0, (int) ceil(($minZ - $this->minZ) / $this->cellSize - 0.5));
        $lastRow = min($this->rows - 1, (int) floor(($maxZ - $this->minZ) / $this->cellSize - 0.5));

        for ($row = $firstRow; $row <= $lastRow; $row++) {
            for ($column = $firstColumn; $column <= $lastColumn; $column++) {
                $this->blocked[$row * $this->columns + $column] = true;
            }
        }
    }

    public function isWalkable(Vec3 $position): bool
    {
        $cell = $this->cellAt($position);

        return $cell !== null && !isset($this->blocked[$cell]);
    }

    /** Whether the straight line between two points stays on walkable cells. */
    public function lineWalkable(Vec3 $from, Vec3 $to): bool
    {
        $dx = $to->x - $from->x;
        $dz = $to->z - $from->z;
        $steps = max(1, (int) ceil(sqrt($dx * $dx + $dz * $dz) / ($this->cellSize * 0.25)));
        for ($i = 0; $i <= $steps; $i++) {
            $t = $i / $steps;
            if (!$this->isWalkable(new Vec3($from->x + $dx * $t, $this->floorY, $from->z + $dz * $t))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Waypoints from $from to $to, all at floor height. An end that is blocked or
     * outside the grid is replaced by the nearest walkable cell within $snap.
     *
     * @return list<Vec3>|null null when there is no way
     */
    public function findPath(Vec3 $from, Vec3 $to, float $snap = 2.0): ?array
    {
        $start = $this->nearestWalkable($from, $snap);
        $goal = $this->nearestWalkable($to, $snap);
        if ($start === null || $goal === null) {
            return null;
        }

        $first = new Vec3($from->x, $this->floorY, $from->z);
        $last = $this->isWalkable($to) ? new Vec3($to->x, $this->floorY, $to->z) : $this->centre($goal);
        if ($this->lineWalkable($first, $last)) {
            return [$first, $last];
        }

        $cells = $this->search($start, $goal);
        if ($cells === null) {
            return null;
        }
        $points = array_map($this->centre(...), $cells);
        $points[] = $last;

        // Keep only the corners: jump to the furthest point reachable in a straight line.
        $path = [$first];
        $anchor = $first;
        $count = count($points);
        for ($i = 0; $i < $count;) {
            $furthest = $i;
            for ($j = $count - 1; $j > $i; $j--) {
                if ($this->lineWalkable($anchor, $points[$j])) {
                    $furthest = $j;
                    break;
                }
            }
            $anchor = $points[$furthest];
            $path[] = $anchor;
            $i = $furthest + 1;
        }

        return $path;
    }

    private function cellAt(Vec3 $position): ?int
    {
        $column = (int) floor(($position->x - $this->minX) / $this->cellSize);
        $row = (int) floor(($position->z - $this->minZ) / $this->cellSize);
        if ($column < 0 || $column >= $this->columns || $row < 0 || $row >= $this->rows) {
            return null;
        }

        return $row * $this->columns + $column;
    }

    private function centre(int $cell): Vec3
    {
        return new Vec3(
            $this->minX + ($cell % $this->columns + 0.5) * $this->cellSize,
            $this->floorY,
            $this->minZ + (intdiv($cell, $this->columns) + 0.5) * $this->cellSize,
        );
    }

    private function nearestWalkable(Vec3 $position, float $snap): ?int
    {
        if ($this->isWalkable($position)) {
            return $this->cellAt($position);
        }
        $reach = (int) ceil($snap / $this->cellSize);
        $column = (int) floor(($position->x - $this->minX) / $this->cellSize);
        $row = (int) floor(($position->z - $this->minZ) / $this->cellSize);
        $best = null;
        $bestDistance = $snap * $snap;
        for ($r = max(0, $row - $reach); $r <= min($this->rows - 1, $row + $reach); $r++) {
            for ($c = max(0, $column - $reach); $c <= min($this->columns - 1, $column + $reach); $c++) {
                $cell = $r * $this->columns + $c;
                if (isset($this->blocked[$cell])) {
                    continue;
                }
                $centre = $this->centre($cell);
                $distance = ($centre->x - $position->x) ** 2 + ($centre->z - $position->z) ** 2;
                if ($distance <= $bestDistance) {
                    $best = $cell;
                    $bestDistance = $distance;
                }
            }
        }

        return $best;
    }

    /**
     * A* over the eight neighbours, never cutting a blocked corner.
     *
     * @return list<int>|null cells from start to goal
     */
    private function search(int $start, int $goal): ?array
    {
        $goalColumn = $goal % $this->columns;
        $goalRow = intdiv($goal, $this->columns);
        /** @var \SplPriorityQueue<array{float, int}, int> $open */
        $open = new \SplPriorityQueue();
        $cost = [$start => 0.0];
        $cameFrom = [];
        $closed = [];
        $order = 0;
        $open->insert($start, [0.0, 0]);

        while (!$open->isEmpty()) {
            /** @var int $current */
            $current = $open->extract();
            if (isset($closed[$current])) {
                continue;
            }
            if ($current === $goal) {
                $cells = [$current];
                while (isset($cameFrom[$current])) {
                    $current = $cameFrom[$current];
                    $cells[] = $current;
                }

                return array_reverse($cells);
            }
            $closed[$current] = true;
            $column = $current % $this->columns;
            $row = intdiv($current, $this->columns);

            for ($dr = -1; $dr <= 1; $dr++) {
                for ($dc = -1; $dc <= 1; $dc++) {
                    $c = $column + $dc;
                    $r = $row + $dr;
                    if (($dc === 0 && $dr === 0) || $c < 0 || $c >= $this->columns || $r < 0 || $r >= $this->rows) {
                        continue;
                    }
                    $next = $r * $this->columns + $c;
                    if (isset($this->blocked[$next]) || isset($closed[$next])) {
                        continue;
                    }
                    $diagonal = $dc !== 0 && $dr !== 0;
                    if ($diagonal && (isset($this->blocked[$row * $this->columns + $c])
                        || isset($this->blocked[$r * $this->columns + $column]))) {
                        continue;
                    }
                    $total = $cost[$current] + ($diagonal ? M_SQRT2 : 1.0);
                    if (isset($cost[$next]) && $total >= $cost[$next]) {
                        continue;
                    }
                    $cost[$next] = $total;
                    $cameFrom[$next] = $current;
                    $dx = abs($c - $goalColumn);
                    $dz = abs($r - $goalRow);
                    $estimate = max($dx, $dz) + (M_SQRT2 - 1.0) * min($dx, $dz);
                    // Highest priority first, so negate; earlier insertions win ties.
                    $open->insert($next, [-($total + $estimate), -(++$order)]);
                }
            }
        }

        return null;
    }
}
