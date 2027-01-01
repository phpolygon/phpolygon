<?php

declare(strict_types=1);

namespace PHPolygon\Geo;

use InvalidArgumentException;

/**
 * How much of a grid is covered by a set of rings, filled by the even-odd rule: holes and the slivers a clipped
 * ring leaves along an edge need no special care. The result is read at the grid's nodes, each node over the cell
 * centred on it, so a contour at 0.5 follows the rings more smoothly than a yes/no mask. Pure, safe in a worker.
 */
final class PolygonRaster
{
    /**
     * @param list<list<array{0: float, 1: float}>> $rings (x, y) in the window's units, any winding
     * @param int $samples supersamples per cell edge
     * @return list<float> 0..1 per node, (columns + 1) * (rows + 1) values, row by row from minY
     */
    public static function coverage(array $rings, float $minX, float $minY, float $maxX, float $maxY, int $columns, int $rows, int $samples = 4): array
    {
        if ($columns < 1 || $rows < 1 || $samples < 1 || $maxX <= $minX || $maxY <= $minY) {
            throw new InvalidArgumentException('The raster needs a window and at least one cell.');
        }
        $cellX = ($maxX - $minX) / $columns;
        $cellY = ($maxY - $minY) / $rows;
        $stepX = $cellX / $samples;
        $stepY = $cellY / $samples;
        $across = ($columns + 1) * $samples;
        $down = ($rows + 1) * $samples;
        // Sample i sits at first + i * step; node k owns the samples k * samples .. (k + 1) * samples - 1.
        $firstX = $minX - $cellX / 2 + $stepX / 2;
        $firstY = $minY - $cellY / 2 + $stepY / 2;

        /** @var array<int, list<float>> $crossings x positions per sample row */
        $crossings = [];
        foreach ($rings as $ring) {
            $count = count($ring);
            for ($i = 0; $i < $count; $i++) {
                [$ax, $ay] = $ring[$i];
                [$bx, $by] = $ring[($i + 1) % $count];
                if ($ay === $by) {
                    continue;
                }
                $from = max(0, (int) ceil((min($ay, $by) - $firstY) / $stepY));
                $to = min($down - 1, (int) ceil((max($ay, $by) - $firstY) / $stepY) - 1);
                for ($row = $from; $row <= $to; $row++) {
                    $crossings[$row][] = $ax + ($bx - $ax) * ($firstY + $row * $stepY - $ay) / ($by - $ay);
                }
            }
        }

        $hits = array_fill(0, ($columns + 1) * ($rows + 1), 0);
        foreach ($crossings as $row => $xs) {
            sort($xs);
            $base = intdiv($row, $samples) * ($columns + 1);
            for ($i = 0, $n = count($xs) - 1; $i < $n; $i += 2) {
                $from = max(0, (int) ceil(($xs[$i] - $firstX) / $stepX));
                $to = min($across, (int) ceil(($xs[$i + 1] - $firstX) / $stepX));
                while ($from < $to) {
                    $node = intdiv($from, $samples);
                    $end = min($to, ($node + 1) * $samples);
                    $hits[$base + $node] += $end - $from;
                    $from = $end;
                }
            }
        }
        $full = $samples * $samples;

        return array_values(array_map(static fn(int $h): float => min(1.0, $h / $full), $hits));
    }
}
