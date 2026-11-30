<?php

declare(strict_types=1);

namespace PHPolygon\Math;

use InvalidArgumentException;

/**
 * A bounded grid of square cells on a horizontal plane, anywhere in the world and
 * turned or mirrored as needed: picking a cell under the pointer and the way back
 * from cell coordinates to world points (for markers and labels).
 *
 * Cell coordinates (x along the column axis, z along the row axis) are continuous;
 * cell (i, j) covers [i, i + 1) x [j, j + 1). The origin is the outer corner of
 * cell (0, 0), its height is the height of the pick plane. For the unturned,
 * unbounded grid at the world origin {@see ScreenPointUnprojector::screenToGridCell()}
 * is enough.
 */
final readonly class PlaneGrid
{
    /**
     * @param Vec3 $columnAxis horizontal unit direction in which x grows
     * @param Vec3 $rowAxis horizontal unit direction in which z grows, at a right angle to it
     */
    public function __construct(
        public Vec3 $origin,
        public float $cellSize,
        public int $columns,
        public int $rows,
        public Vec3 $columnAxis = new Vec3(1.0, 0.0, 0.0),
        public Vec3 $rowAxis = new Vec3(0.0, 0.0, 1.0),
    ) {
        if ($cellSize <= 0.0 || $columns < 1 || $rows < 1) {
            throw new InvalidArgumentException('PlaneGrid: cell size, columns and rows must be positive.');
        }
        foreach ([$columnAxis, $rowAxis] as $axis) {
            if (abs($axis->y) > 1e-9 || abs($axis->lengthSquared() - 1.0) > 1e-6) {
                throw new InvalidArgumentException('PlaneGrid: the axes must be horizontal unit vectors.');
            }
        }
        if (abs($columnAxis->dot($rowAxis)) > 1e-6) {
            throw new InvalidArgumentException('PlaneGrid: the axes must be at a right angle.');
        }
    }

    /** World point at cell coordinates ($x, $z), $lift above the plane. */
    public function world(float $x, float $z, float $lift = 0.0): Vec3
    {
        $u = $x * $this->cellSize;
        $w = $z * $this->cellSize;

        return new Vec3(
            $this->origin->x + $this->columnAxis->x * $u + $this->rowAxis->x * $w,
            $this->origin->y + $lift,
            $this->origin->z + $this->columnAxis->z * $u + $this->rowAxis->z * $w,
        );
    }

    /**
     * Cell coordinates of a world point; its height does not matter.
     *
     * @return array{0: float, 1: float} x, z
     */
    public function local(Vec3 $world): array
    {
        $dx = $world->x - $this->origin->x;
        $dz = $world->z - $this->origin->z;

        return [
            ($dx * $this->columnAxis->x + $dz * $this->columnAxis->z) / $this->cellSize,
            ($dx * $this->rowAxis->x + $dz * $this->rowAxis->z) / $this->cellSize,
        ];
    }

    /**
     * Cell coordinates under a screen point, on or beside the grid.
     *
     * @return array{0: float, 1: float}|null null when the view ray does not meet the plane
     */
    public function localAt(ScreenPointUnprojector $view, float $screenX, float $screenY): ?array
    {
        $point = $view->screenToGround($screenX, $screenY, $this->origin->y);

        return $point === null ? null : $this->local($point);
    }

    /**
     * The cell under a screen point.
     *
     * @return array{0: int, 1: int}|null column and row; null beside the grid
     */
    public function cellAt(ScreenPointUnprojector $view, float $screenX, float $screenY): ?array
    {
        $local = $this->localAt($view, $screenX, $screenY);
        if ($local === null || !$this->contains($local[0], $local[1])) {
            return null;
        }

        return [(int) $local[0], (int) $local[1]];
    }

    /**
     * The cell closest to a screen point, also from beside the grid: for the far end
     * of a drag.
     *
     * @return array{0: int, 1: int}|null null only when the view ray does not meet the plane
     */
    public function nearestCell(ScreenPointUnprojector $view, float $screenX, float $screenY): ?array
    {
        $local = $this->localAt($view, $screenX, $screenY);
        if ($local === null) {
            return null;
        }

        return [
            max(0, min($this->columns - 1, (int) floor($local[0]))),
            max(0, min($this->rows - 1, (int) floor($local[1]))),
        ];
    }

    /** Whether cell coordinates lie on the grid. */
    public function contains(float $x, float $z): bool
    {
        return $x >= 0.0 && $x < $this->columns && $z >= 0.0 && $z < $this->rows;
    }
}
