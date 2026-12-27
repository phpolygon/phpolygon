<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Visibility;

use PHPUnit\Framework\TestCase;
use PHPolygon\Visibility\SpatialIndex;

/**
 * A game that hands tens of thousands of renderers over to instancing removes them from the index in
 * one frame, thousands of them from the same cell. The cell's bounds must therefore not be rebuilt
 * once per removal (that is quadratic), and must still be exact when they are read.
 */
final class SpatialIndexRemoveCostTest extends TestCase
{
    public function testEmptyingACrowdedCellDoesNotScanItOncePerRemoval(): void
    {
        $index = new SpatialIndex();
        for ($handle = 1; $handle <= 20_000; $handle++) {
            $index->register($handle, 1.0, 1.0, 1.0, 0.5);
        }

        $start = hrtime(true);
        for ($handle = 1; $handle < 20_000; $handle++) {
            $index->remove($handle);
        }
        $seconds = (hrtime(true) - $start) / 1e9;

        // Linear is a few milliseconds; one scan per removal is 200 million member visits.
        self::assertLessThan(1.0, $seconds);
        self::assertSame([20_000], $index->handlesInCell(SpatialIndex::cellKeyFor(1.0, 1.0)));
    }

    public function testTheBoundsShrinkWhenTheEntriesThatDefinedThemAreGone(): void
    {
        $index = new SpatialIndex();
        $cell = SpatialIndex::cellKeyFor(1.0, 1.0);
        $index->register(1, 1.0, 0.0, 1.0, 1.0);
        $index->register(2, 2.0, 50.0, 2.0, 8.0);
        $index->register(3, 3.0, -20.0, 3.0, 2.0);

        $index->remove(2);
        $index->remove(3);
        $extent = $index->cellExtent($cell);

        self::assertNotNull($extent);
        self::assertSame([-1.0, 1.0, 1.0], [$extent['loY'], $extent['hiY'], $extent['maxRadius']]);
    }

    public function testAnEntryAddedAfterARemovalIsInTheBounds(): void
    {
        $index = new SpatialIndex();
        $cell = SpatialIndex::cellKeyFor(1.0, 1.0);
        $index->register(1, 1.0, 0.0, 1.0, 1.0);
        $index->register(2, 2.0, 50.0, 2.0, 8.0);

        $index->remove(2);
        $index->register(3, 3.0, 10.0, 3.0, 4.0);
        $extent = $index->cellExtent($cell);

        self::assertNotNull($extent);
        self::assertSame([-1.0, 14.0, 4.0], [$extent['loY'], $extent['hiY'], $extent['maxRadius']]);
    }

    public function testACellThatEmptiesAndFillsAgainStartsFresh(): void
    {
        $index = new SpatialIndex();
        $cell = SpatialIndex::cellKeyFor(1.0, 1.0);
        $index->register(1, 1.0, 40.0, 1.0, 9.0);
        $index->register(2, 1.0, 0.0, 1.0, 1.0);
        $index->remove(1);
        $index->remove(2);
        $index->register(3, 1.0, 5.0, 1.0, 1.0);
        $extent = $index->cellExtent($cell);

        self::assertNotNull($extent);
        self::assertSame([4.0, 6.0, 1.0], [$extent['loY'], $extent['hiY'], $extent['maxRadius']]);
    }
}
