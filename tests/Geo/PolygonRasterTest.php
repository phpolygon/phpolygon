<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Geo;

use InvalidArgumentException;
use PHPolygon\Geo\PolygonRaster;
use PHPUnit\Framework\TestCase;

final class PolygonRasterTest extends TestCase
{
    private const SQUARE = [[0.0, 0.0], [2.0, 0.0], [2.0, 2.0], [0.0, 2.0]];

    public function testNodesReadTheShareOfTheirOwnCellThatIsCovered(): void
    {
        // Nodes at 0, 1, 2, 3, 4 in both directions; the square ends on node 2.
        $values = PolygonRaster::coverage([self::SQUARE], 0.0, 0.0, 4.0, 4.0, 4, 4);

        self::assertCount(25, $values);
        self::assertEqualsWithDelta(0.25, $values[0], 1e-9);   // corner of the square
        self::assertEqualsWithDelta(1.0, $values[6], 1e-9);    // (1, 1), inside
        self::assertEqualsWithDelta(0.5, $values[7], 1e-9);    // (2, 1), on an edge
        self::assertEqualsWithDelta(0.25, $values[12], 1e-9);  // (2, 2), outer corner
        self::assertSame(0.0, $values[24]);
    }

    public function testAHoleIsOutside(): void
    {
        $hole = [[1.0, 1.0], [3.0, 1.0], [3.0, 3.0], [1.0, 3.0]];
        $outer = [[0.0, 0.0], [4.0, 0.0], [4.0, 4.0], [0.0, 4.0]];
        $values = PolygonRaster::coverage([$outer, $hole], 0.0, 0.0, 4.0, 4.0, 4, 4);

        self::assertSame(0.0, $values[12]);
        self::assertEqualsWithDelta(1.0, PolygonRaster::coverage([$outer], 0.0, 0.0, 4.0, 4.0, 4, 4)[12], 1e-9);
    }

    public function testRowsRunFromTheLowestYAndWindingDoesNotMatter(): void
    {
        $low = [[0.0, 0.0], [4.0, 0.0], [4.0, 1.0], [0.0, 1.0]];
        $values = PolygonRaster::coverage([array_reverse($low)], 0.0, 0.0, 4.0, 4.0, 4, 4);

        self::assertGreaterThan(0.4, $values[2]);
        self::assertSame(0.0, $values[22]);
    }

    public function testRingsOutsideTheWindowAreIgnored(): void
    {
        $far = [[10.0, 10.0], [12.0, 10.0], [12.0, 12.0]];

        self::assertSame(array_fill(0, 9, 0.0), PolygonRaster::coverage([$far], 0.0, 0.0, 2.0, 2.0, 2, 2));
    }

    public function testRefusesAnEmptyGrid(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PolygonRaster::coverage([self::SQUARE], 0.0, 0.0, 1.0, 1.0, 0, 4);
    }
}
