<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Visibility;

use PHPUnit\Framework\TestCase;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Frustum;
use PHPolygon\Visibility\EntryKind;
use PHPolygon\Visibility\SpatialIndex;

/**
 * Re-registering a handle is the per-frame hot path of the visibility service (every moved entity):
 * an unchanged entry must not touch the index, a move within one cell updates it in place, and the
 * result must be what a remove + register would have produced.
 */
final class SpatialIndexReregisterTest extends TestCase
{
    public function testRegisteringTheSameEntryAgainLeavesTheVersionAlone(): void
    {
        $index = new SpatialIndex();
        $index->register(1, 10.0, 2.0, 10.0, 1.5, castsShadow: true);
        $version = $index->version();

        $index->register(1, 10.0, 2.0, 10.0, 1.5, castsShadow: true);

        self::assertSame($version, $index->version());
        self::assertSame([1], $index->handlesInCell(SpatialIndex::cellKeyFor(10.0, 10.0)));
    }

    public function testAnyChangedFieldCountsAsAChange(): void
    {
        $index = new SpatialIndex();
        $index->register(1, 10.0, 2.0, 10.0, 1.5);
        $variants = [
            [10.5, 2.0, 10.0, 1.5, true, EntryKind::Entity, null],
            [10.0, 2.5, 10.0, 1.5, true, EntryKind::Entity, null],
            [10.0, 2.0, 10.5, 1.5, true, EntryKind::Entity, null],
            [10.0, 2.0, 10.0, 2.0, true, EntryKind::Entity, null],
            [10.0, 2.0, 10.0, 1.5, false, EntryKind::Entity, null],
            [10.0, 2.0, 10.0, 1.5, true, EntryKind::Chunk, null],
            [10.0, 2.0, 10.0, 1.5, true, EntryKind::Entity, 7],
        ];
        foreach ($variants as [$x, $y, $z, $r, $casts, $kind, $owner]) {
            $before = $index->version();
            $index->register(1, $x, $y, $z, $r, castsShadow: $casts, kind: $kind, owner: $owner);
            self::assertNotSame($before, $index->version(), 'a changed entry must bump the version');
            $index->register(1, 10.0, 2.0, 10.0, 1.5);
        }
    }

    public function testAMoveWithinOneCellKeepsTheHandleAtTheEndOfItsCell(): void
    {
        $index = new SpatialIndex();
        $index->register(1, 1.0, 0.0, 1.0, 1.0);
        $index->register(2, 2.0, 0.0, 2.0, 1.0);
        $index->register(3, 3.0, 0.0, 3.0, 1.0);

        $index->register(1, 1.5, 0.0, 1.0, 1.0);

        // Same as remove + register: the moved handle is last.
        self::assertSame([2, 3, 1], $index->handlesInCell(SpatialIndex::cellKeyFor(1.0, 1.0)));
        $entry = $index->entry(1);
        self::assertNotNull($entry);
        self::assertSame(1.5, $entry['x']);
    }

    /**
     * Random registrations, in-cell moves, cell changes and removals leave the index
     * exactly where a fresh index built from the survivors would be.
     */
    public function testRandomChurnMatchesAnIndexBuiltFromScratch(): void
    {
        mt_srand(4242);
        $planeSets = [
            Frustum::planes(
                Mat4::perspective(deg2rad(60.0), 1.5, 0.1, 400.0),
                Mat4::lookAt(new Vec3(0.0, 5.0, 0.0), new Vec3(1.0, 5.0, -1.0), new Vec3(0.0, 1.0, 0.0)),
            ),
            Frustum::planes(
                Mat4::perspective(deg2rad(90.0), 1.0, 0.1, 150.0),
                Mat4::lookAt(new Vec3(40.0, 30.0, 40.0), new Vec3(0.0, 0.0, 0.0), new Vec3(0.0, 1.0, 0.0)),
            ),
        ];
        $index = new SpatialIndex();
        /** @var array<int, array{0: float, 1: float, 2: float, 3: float, 4: bool}> $live */
        $live = [];
        for ($step = 0; $step < 3000; $step++) {
            $handle = mt_rand(1, 120);
            $roll = mt_rand(0, 9);
            if ($roll === 0) {
                $index->remove($handle);
                unset($live[$handle]);
                continue;
            }
            if (isset($live[$handle]) && $roll < 7) {
                // Small move: mostly stays in its cell, sometimes changes the extent.
                [$x, $y, $z, $r] = $live[$handle];
                $x += (mt_rand(0, 200) - 100) / 100.0;
                $z += (mt_rand(0, 200) - 100) / 100.0;
                $y += (mt_rand(0, 100) - 50) / 100.0;
                $r = $roll === 6 ? mt_rand(1, 40) / 10.0 : $r;
            } else {
                $x = mt_rand(-150, 150) / 2.0;
                $z = mt_rand(-150, 150) / 2.0;
                $y = mt_rand(-20, 60) / 2.0;
                $r = mt_rand(1, 60) / 10.0;
            }
            $casts = mt_rand(0, 5) !== 0;
            $index->register($handle, $x, $y, $z, $r, castsShadow: $casts);
            unset($live[$handle]);
            $live[$handle] = [$x, $y, $z, $r, $casts];
        }

        $fresh = new SpatialIndex();
        foreach ($live as $handle => [$x, $y, $z, $r, $casts]) {
            $fresh->register($handle, $x, $y, $z, $r, castsShadow: $casts);
        }

        self::assertEqualsCanonicalizing($fresh->allHandles(), $index->allHandles());
        foreach ($fresh->allHandles() as $handle) {
            self::assertSame($fresh->entry($handle), $index->entry($handle));
        }
        self::assertEqualsCanonicalizing($fresh->cellKeys(), $index->cellKeys());
        foreach ($fresh->cellKeys() as $cell) {
            self::assertEqualsCanonicalizing($fresh->handlesInCell($cell), $index->handlesInCell($cell));
        }
        // The cell bounds themselves, not only what they classify.
        $bounds = static function (SpatialIndex $i): array {
            $p = new \ReflectionProperty(SpatialIndex::class, 'cellBounds');
            /** @var array<string, array{loY: float, hiY: float, maxRadius: float}> $b */
            $b = $p->getValue($i);
            ksort($b);
            return $b;
        };
        self::assertEquals($bounds($fresh), $bounds($index));
        foreach ($planeSets as $planes) {
            [$freshInside, $freshCut] = $fresh->classify($planes);
            [$inside, $cut] = $index->classify($planes);
            self::assertEqualsCanonicalizing(array_keys($freshInside), array_keys($inside));
            self::assertEqualsCanonicalizing(array_keys($freshCut), array_keys($cut));
        }
    }
}
