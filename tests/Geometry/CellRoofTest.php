<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Geometry;

use PHPUnit\Framework\TestCase;
use PHPolygon\Geometry\CellRoof;
use PHPolygon\Geometry\CellRoofFraming;
use PHPolygon\Geometry\CellRoofShape;
use PHPolygon\Geometry\ConvexSolidMesh;
use PHPolygon\Math\Vec3;

final class CellRoofTest extends TestCase
{
    /** 2 cells wide (u 0..4), 1 deep (v 0..2): the ridge runs along u. */
    private static function gable(): CellRoof
    {
        return new CellRoof([[0, 0], [1, 0]], CellRoofShape::Gable, cellSize: 2.0, pitch: 0.5, eaveHeight: 0.1);
    }

    public function testGableHeightFallsFromTheRidgeToBothEaves(): void
    {
        $roof = self::gable();

        self::assertTrue($roof->ridgeAlongU());
        self::assertEqualsWithDelta(0.1, $roof->heightAt(1.0, 0.0), 1e-12);
        self::assertEqualsWithDelta(0.6, $roof->heightAt(1.0, 1.0), 1e-12);
        self::assertEqualsWithDelta(0.1, $roof->heightAt(1.0, 2.0), 1e-12);
        // Beyond the footprint the slope continues under the eave.
        self::assertEqualsWithDelta(-0.15, $roof->heightAt(1.0, 2.5), 1e-12);
    }

    public function testADeeperFootprintTurnsTheRidge(): void
    {
        $roof = new CellRoof([[0, 0], [0, 1]], CellRoofShape::Gable);

        self::assertFalse($roof->ridgeAlongU());
        self::assertEqualsWithDelta(0.25, $roof->heightAt(0.5, 0.3), 1e-12);
        self::assertEqualsWithDelta(0.0, $roof->heightAt(1.0, 0.3), 1e-12);
    }

    public function testShedRisesWithVAndHonoursTheMaximum(): void
    {
        $roof = new CellRoof([[0, 0], [0, 1], [0, 2], [0, 3]], CellRoofShape::Shed, pitch: 0.5, eaveHeight: 0.2, maxRise: 1.0);

        self::assertEqualsWithDelta(0.2, $roof->heightAt(0.5, 0.0), 1e-12);
        self::assertEqualsWithDelta(0.7, $roof->heightAt(0.5, 2.0), 1e-12);
        self::assertEqualsWithDelta(1.2, $roof->heightAt(0.5, 4.0), 1e-12);
    }

    public function testPiecesSplitAtTheRidge(): void
    {
        self::assertSame([[0.0, 2.0, 0.0, 1.0], [0.0, 2.0, 1.0, 2.0]], self::gable()->pieces(0, 0));
        $shed = new CellRoof([[0, 0]], CellRoofShape::Shed, cellSize: 2.0);
        self::assertSame([[0.0, 2.0, 0.0, 2.0]], $shed->pieces(0, 0));
    }

    public function testOverhangOnlyOnFreeAllowedSides(): void
    {
        $roof = new CellRoof([[0, 0], [1, 0]], CellRoofShape::Shed);

        self::assertSame([[-0.25, 1.0, -0.25, 1.25]], $roof->pieces(0, 0, 0.25));
        $noBack = static fn (int $x, int $z): bool => $z >= 0 && $x >= 0 && !$roof->covers($x, $z);
        self::assertSame([[0.0, 1.0, 0.0, 1.25]], $roof->pieces(0, 0, 0.25, $noBack));
    }

    public function testEdgesFollowTheRidge(): void
    {
        $roof = self::gable();

        // The gable end is split at the ridge, the eave side is one segment per half it touches.
        self::assertSame([[[0.0, 0.0], [0.0, 1.0]], [[0.0, 1.0], [0.0, 2.0]]], $roof->edge(0, 0, -1, 0));
        self::assertSame([[[0.0, 0.0], [2.0, 0.0]]], $roof->edge(0, 0, 0, -1));
    }

    public function testTheSheetLiesOnTheSurface(): void
    {
        $roof = self::gable();
        $bodies = $roof->sheet(0, 0, thickness: 0.2, overhang: 0.5);

        self::assertCount(2, $bodies);
        foreach ($bodies as [$top, $bottom]) {
            self::assertCount(4, $top);
            foreach ($top as $i => $point) {
                self::assertEqualsWithDelta($roof->heightAt($point->x, $point->z), $bottom[$i]->y, 1e-12);
                self::assertEqualsWithDelta(0.2, $point->y - $bottom[$i]->y, 1e-12);
            }
            self::assertSame(12, ConvexSolidMesh::prism($top, $bottom)->triangleCount());
        }
    }

    public function testGablesCloseEveryFreeSideDownToTheBase(): void
    {
        $roof = self::gable();
        $walls = $roof->gables(0, 0, thickness: 0.2);

        // Front, back and the left gable end in two halves; the right side borders a roof cell.
        self::assertCount(4, $walls);
        foreach ($walls as [$top, $bottom]) {
            foreach ($bottom as $i => $point) {
                self::assertSame(0.0, $point->y);
                self::assertSame([$top[$i]->x, $top[$i]->z], [$point->x, $point->z]);
            }
            // Set inwards, never outside the cell.
            foreach ($top as $point) {
                self::assertTrue($point->x >= 0.0 && $point->x <= 2.0 && $point->z >= 0.0 && $point->z <= 2.0);
            }
        }
    }

    public function testAFlatEdgeGetsNoWall(): void
    {
        $roof = new CellRoof([[0, 0]], CellRoofShape::Shed);

        // The low side lies on the base: three walls instead of four.
        self::assertCount(3, $roof->gables(0, 0, 0.1));
        self::assertCount(4, $roof->gables(0, 0, 0.1, minHeight: -1.0));
    }

    public function testCellsOutsideTheRoofGiveNothing(): void
    {
        $roof = self::gable();

        self::assertSame([], $roof->sheet(5, 5, 0.1));
        self::assertSame([], $roof->gables(5, 5, 0.1));
        self::assertSame([], $roof->framing(5, 5));
        $empty = new CellRoof([], CellRoofShape::Gable);
        self::assertSame(0.0, $empty->heightAt(1.0, 1.0));
        self::assertSame([[0.0, 1.0, 0.0, 1.0]], $empty->pieces(0, 0));
    }

    public function testACourtyardGetsWallsTowardsIt(): void
    {
        $cells = [];
        for ($x = 0; $x < 3; $x++) {
            for ($z = 0; $z < 3; $z++) {
                if ($x !== 1 || $z !== 1) {
                    $cells[] = [$x, $z];
                }
            }
        }
        $roof = new CellRoof($cells, CellRoofShape::Shed);

        self::assertFalse($roof->covers(1, 1));
        // Cell (1, 0): outer front (height 0, no wall) and the side facing the hole.
        self::assertCount(1, $roof->gables(1, 0, 0.1));
    }

    public function testFramingFollowsTheSlope(): void
    {
        $roof = new CellRoof([[0, 0]], CellRoofShape::Shed, cellSize: 2.0, pitch: 0.5);
        $framing = new CellRoofFraming(rafters: [0.25, 0.75], rafterSize: 0.1, purlinSize: 0.2, postSize: 0.15, purlinDrop: 0.1);
        $beams = $roof->framing(0, 0, $framing);

        // Two rafters, two purlins and one post (only the high end is high enough).
        self::assertCount(5, $beams);
        self::assertEquals([new Vec3(0.5, 0.05, 0.0), new Vec3(0.5, 1.0, 2.0), 0.1], $beams[0]);
        self::assertSame(0.2, $beams[2][2]);
        self::assertEquals([new Vec3(1.0, 0.0, 2.0), new Vec3(1.0, 0.9, 2.0), 0.15], $beams[4]);
    }

    public function testAGableFrameHasPiecesOnBothSidesOfTheRidge(): void
    {
        $framing = new CellRoofFraming(rafters: [0.5]);

        self::assertGreaterThanOrEqual(6, count(self::gable()->framing(0, 0, $framing)));
    }
}
