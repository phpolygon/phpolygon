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
    /** Cost of a straight and a diagonal step; 99 / 70 is the square root of two within 0.005 %. */
    private const int STRAIGHT = 70;
    private const int DIAGONAL = 99;

    /**
     * One byte per cell, "\1" = blocked, with a blocked rim of one cell around the
     * grid, so neighbours need no bounds checks. A cell index addresses this string.
     */
    private string $walls;

    private readonly int $stride;

    /** Cells a search expands before it first checks whether the goal is walled in. */
    private const int FIRST_ENCLOSURE_CHECK = 1024;

    /**
     * Connected components walked completely. Blocking cells only ever separates,
     * so what they rule out stays ruled out.
     *
     * @var list<array<int, true>>
     */
    private array $regions = [];

    private int $revision = 0;
    public readonly int $columns;
    public readonly int $rows;

    public function __construct(
        public readonly float $minX,
        public readonly float $minZ,
        private readonly float $maxX,
        private readonly float $maxZ,
        public readonly float $cellSize = 0.5,
        public readonly float $floorY = 0.0,
    ) {
        if ($cellSize <= 0.0 || $maxX <= $minX || $maxZ <= $minZ) {
            throw new \InvalidArgumentException('A navigation grid needs a positive cell size and area.');
        }
        $this->columns = (int) ceil(($maxX - $minX) / $cellSize);
        $this->rows = (int) ceil(($maxZ - $minZ) / $cellSize);
        $this->stride = $this->columns + 2;
        $rim = str_repeat("\1", $this->stride);
        $this->walls = $rim . str_repeat("\1" . str_repeat("\0", $this->columns) . "\1", $this->rows) . $rim;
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

        $changed = false;
        for ($row = $firstRow; $row <= $lastRow; $row++) {
            for ($column = $firstColumn; $column <= $lastColumn; $column++) {
                $cell = $this->index($column, $row);
                if ($this->walls[$cell] === "\0") {
                    $this->walls[$cell] = "\1";
                    $changed = true;
                }
            }
        }
        if ($changed) {
            $this->revision++;
            $this->regions = [];
        }
    }

    /** Counts the changes of the blocked cells, so a holder of a {@see snapshot()} knows when it is stale. */
    public function revision(): int
    {
        return $this->revision;
    }

    /**
     * The grid as plain values, for {@see fromSnapshot()} in another thread.
     *
     * @return array{float, float, float, float, float, float, string, int}
     */
    public function snapshot(): array
    {
        return [$this->minX, $this->minZ, $this->maxX, $this->maxZ, $this->cellSize, $this->floorY, $this->walls, $this->revision];
    }

    /** @param array{float, float, float, float, float, float, string, int} $snapshot */
    public static function fromSnapshot(array $snapshot): self
    {
        [$minX, $minZ, $maxX, $maxZ, $cellSize, $floorY, $walls, $revision] = $snapshot;
        $grid = new self($minX, $minZ, $maxX, $maxZ, $cellSize, $floorY);
        $grid->walls = $walls;
        $grid->revision = $revision;

        return $grid;
    }
    public function isWalkable(Vec3 $position): bool
    {
        $cell = $this->cellAt($position);

        return $cell !== null && $this->walls[$cell] === "\0";
    }

    /** Whether the straight line between two points stays on walkable cells. */
    public function lineWalkable(Vec3 $from, Vec3 $to): bool
    {
        return $this->lineClear($from->x, $from->z, $to->x, $to->z);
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

        return $this->smooth($first, $cells, $last);
    }

    /**
     * Keep only the corners: jump to the furthest point reachable in a straight line.
     *
     * Only the cells where the way turns are tried, furthest first; between the one
     * found and the next turn the reach is then narrowed down by halving.
     *
     * @param list<int> $cells
     * @return list<Vec3>
     */
    private function smooth(Vec3 $first, array $cells, Vec3 $last): array
    {
        $count = count($cells);
        $xs = $zs = [];
        foreach ($cells as $cell) {
            $xs[] = $this->minX + ($cell % $this->stride - 0.5) * $this->cellSize;
            $zs[] = $this->minZ + (intdiv($cell, $this->stride) - 0.5) * $this->cellSize;
        }
        $xs[] = $last->x;
        $zs[] = $last->z;

        $turns = [];
        for ($i = 1; $i < $count - 1; $i++) {
            if ($cells[$i] - $cells[$i - 1] !== $cells[$i + 1] - $cells[$i]) {
                $turns[] = $i;
            }
        }
        $turns[] = $count - 1;
        $turns[] = $count; // $last

        $path = [$first];
        $x = $first->x;
        $z = $first->z;
        $turnCount = count($turns);
        $ahead = 0; // first turn not yet passed
        for ($i = 0; $i <= $count;) {
            while ($turns[$ahead] < $i) {
                $ahead++;
            }
            // Without any visible point the path takes the next cell.
            $furthest = $i;
            $limit = $turns[$ahead];
            for ($t = $turnCount - 1; $t >= $ahead; $t--) {
                $turn = $turns[$t];
                if ($this->lineClear($x, $z, $xs[$turn], $zs[$turn])) {
                    $furthest = $turn;
                    $limit = $turns[$t + 1] ?? $turn;
                    break;
                }
            }
            while ($limit - $furthest > 1) {
                $middle = ($furthest + $limit) >> 1;
                if ($this->lineClear($x, $z, $xs[$middle], $zs[$middle])) {
                    $furthest = $middle;
                } else {
                    $limit = $middle;
                }
            }
            $x = $xs[$furthest];
            $z = $zs[$furthest];
            $path[] = $furthest === $count ? $last : new Vec3($x, $this->floorY, $z);
            $i = $furthest + 1;
        }

        return $path;
    }

    private function lineClear(float $fromX, float $fromZ, float $toX, float $toZ): bool
    {
        $dx = $toX - $fromX;
        $dz = $toZ - $fromZ;
        $steps = max(1, (int) ceil(sqrt($dx * $dx + $dz * $dz) / ($this->cellSize * 0.25)));
        $walls = $this->walls;
        $minX = $this->minX;
        $minZ = $this->minZ;
        $cellSize = $this->cellSize;
        $columns = $this->columns;
        $rows = $this->rows;
        $stride = $this->stride;
        for ($i = 0; $i <= $steps; $i++) {
            $t = $i / $steps;
            $column = ($fromX + $dx * $t - $minX) / $cellSize;
            $row = ($fromZ + $dz * $t - $minZ) / $cellSize;
            if ($column < 0.0 || $column >= $columns || $row < 0.0 || $row >= $rows
                || $walls[((int) $row + 1) * $stride + (int) $column + 1] !== "\0") {
                return false;
            }
        }

        return true;
    }

    private function index(int $column, int $row): int
    {
        return ($row + 1) * $this->stride + $column + 1;
    }
    private function cellAt(Vec3 $position): ?int
    {
        $column = (int) floor(($position->x - $this->minX) / $this->cellSize);
        $row = (int) floor(($position->z - $this->minZ) / $this->cellSize);
        if ($column < 0 || $column >= $this->columns || $row < 0 || $row >= $this->rows) {
            return null;
        }

        return $this->index($column, $row);
    }

    private function centre(int $cell): Vec3
    {
        return new Vec3(
            $this->minX + ($cell % $this->stride - 0.5) * $this->cellSize,
            $this->floorY,
            $this->minZ + (intdiv($cell, $this->stride) - 0.5) * $this->cellSize,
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
                $cell = $this->index($c, $r);
                if ($this->walls[$cell] !== "\0") {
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
     * Costs are integers, so the open list is a bucket per estimated total with a
     * heap over the few totals in use. Within a bucket the latest entry goes first,
     * which follows one of many equally good ways instead of widening all of them.
     *
     * @return list<int>|null cells from start to goal
     */
    private function search(int $start, int $goal): ?array
    {
        foreach ($this->regions as $region) {
            if (isset($region[$start]) !== isset($region[$goal])) {
                return null;
            }
        }

        $walls = $this->walls;
        $stride = $this->stride;
        $goalColumn = $goal % $stride;
        $goalRow = intdiv($goal, $stride);
        // Step to the neighbour, the two cells it passes between (none for a straight step), price.
        $moves = [
            [-$stride, 0, 0, self::STRAIGHT],
            [-1, 0, 0, self::STRAIGHT],
            [1, 0, 0, self::STRAIGHT],
            [$stride, 0, 0, self::STRAIGHT],
            [-$stride - 1, -$stride, -1, self::DIAGONAL],
            [-$stride + 1, -$stride, 1, self::DIAGONAL],
            [$stride - 1, $stride, -1, self::DIAGONAL],
            [$stride + 1, $stride, 1, self::DIAGONAL],
        ];
        $cost = [$start => 0];
        $cameFrom = [];
        $closed = [];
        $buckets = [0 => [$start]];
        /** @var \SplMinHeap<int> $totals */
        $totals = new \SplMinHeap();
        $totals->insert(0);
        $expanded = 0;
        $check = self::FIRST_ENCLOSURE_CHECK;

        while (!$totals->isEmpty()) {
            $total = $totals->top();
            /** @var int $current a bucket in the heap is never empty */
            $current = array_pop($buckets[$total]);
            if (!$buckets[$total]) {
                unset($buckets[$total]);
                $totals->extract();
            }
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
            // A walled-in goal is found from its own side, for no more than the search has cost so far.
            if (++$expanded === $check) {
                $enclosure = $this->enclosure($goal, $start, $check);
                if ($enclosure !== null) {
                    $this->regions[] = $enclosure;

                    return null;
                }
                $check *= 2;
            }
            $reached = $cost[$current];

            foreach ($moves as [$step, $sideA, $sideB, $price]) {
                $next = $current + $step;
                if ($walls[$next] !== "\0" || isset($closed[$next])
                    || $walls[$current + $sideA] !== "\0" || $walls[$current + $sideB] !== "\0") {
                    continue;
                }
                $length = $reached + $price;
                if (isset($cost[$next]) && $length >= $cost[$next]) {
                    continue;
                }
                $cost[$next] = $length;
                $cameFrom[$next] = $current;
                $dx = abs($next % $stride - $goalColumn);
                $dz = abs(intdiv($next, $stride) - $goalRow);
                $estimate = $length + ($dx > $dz
                    ? self::STRAIGHT * $dx + (self::DIAGONAL - self::STRAIGHT) * $dz
                    : self::STRAIGHT * $dz + (self::DIAGONAL - self::STRAIGHT) * $dx);
                if (!isset($buckets[$estimate])) {
                    $totals->insert($estimate);
                }
                $buckets[$estimate][] = $next;
            }
        }
        // Everything reachable from the start has been visited: remember it.
        $this->regions[] = $closed;

        return null;
    }

    /**
     * The cells connected to $from, unless $sought is among them or there are more
     * than $limit. Four neighbours suffice: a diagonal step needs both cells beside it.
     *
     * @return array<int, true>|null
     */
    private function enclosure(int $from, int $sought, int $limit): ?array
    {
        $seen = [$from => true];
        $open = [$from];
        while ($open) {
            $current = array_pop($open);
            foreach ([1, -1, $this->stride, -$this->stride] as $step) {
                $next = $current + $step;
                if (isset($seen[$next]) || $this->walls[$next] !== "\0") {
                    continue;
                }
                if ($next === $sought || count($seen) >= $limit) {
                    return null;
                }
                $seen[$next] = true;
                $open[] = $next;
            }
        }

        return $seen;
    }
}
