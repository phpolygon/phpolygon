<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Physics;

use PHPUnit\Framework\TestCase;
use PHPolygon\Math\Vec3;
use PHPolygon\Physics\BVH;
use PHPolygon\Physics\CellColliderGrid;
use PHPolygon\Physics\GroundQuery;
use PHPolygon\Physics\Triangle;

class GroundQueryTest extends TestCase
{
    private static function gridWith(array $boxes, array $triangles = []): CellColliderGrid
    {
        $grid = new CellColliderGrid();
        $grid->add('c', CellColliderGrid::packBoxes($boxes));
        $grid->addTriangles('c', CellColliderGrid::packTriangles($triangles));
        $grid->setActive(['c']);

        return $grid;
    }

    public function testHighestIsTheTopOfTheBoxUnderTheFootprintAtOrBelowTheStartHeight(): void
    {
        $q = new GroundQuery(self::gridWith([[1, -5.0, -1.0, -5.0, 5.0, 0.0, 5.0], [2, -5.0, 0.0, -5.0, 5.0, 3.0, 5.0]]));

        $this->assertEqualsWithDelta(3.0, $q->highest(0.0, 0.0, 0.3, 10.0), 1e-6);
        $this->assertEqualsWithDelta(0.0, $q->highest(0.0, 0.0, 0.3, 2.0), 1e-6, 'the 3 m slab lies above the start height');
        $this->assertNull($q->highest(20.0, 0.0, 0.3, 10.0), 'no box there: the void');
        $this->assertNull($q->highest(0.0, 0.0, 0.3, -5.0), 'everything lies above');
    }

    public function testHighestSeesGridTrianglesEcsBoxesMeshesAndTerrain(): void
    {
        $tri = [[0, 2, 0, 0, 2, 10, 10, 2, 10], [0, 2, 0, 10, 2, 10, 10, 2, 0]];
        $q = new GroundQuery(self::gridWith([], $tri));
        $this->assertEqualsWithDelta(2.0, $q->highest(5.0, 5.0, 0.3, 10.0), 1e-5);

        $ecsBox = new GroundQuery(null, [['entityId' => 5, 'min' => new Vec3(0.0, 0.0, 0.0), 'max' => new Vec3(4.0, 1.5, 4.0)]]);
        $this->assertEqualsWithDelta(1.5, $ecsBox->highest(2.0, 2.0, 0.3, 10.0), 1e-6);

        $bvh = BVH::build([
            new Triangle(new Vec3(0.0, 4.0, 0.0), new Vec3(0.0, 4.0, 10.0), new Vec3(10.0, 4.0, 10.0)),
            new Triangle(new Vec3(0.0, 4.0, 0.0), new Vec3(10.0, 4.0, 10.0), new Vec3(10.0, 4.0, 0.0)),
        ]);
        $mesh = new GroundQuery(null, [], [['entityId' => 6, 'bvh' => $bvh]]);
        $this->assertEqualsWithDelta(4.0, $mesh->highest(5.0, 5.0, 0.3, 10.0), 1e-6);

        $terrain = new GroundQuery(null, [], [], [], static fn (float $x, float $z): ?float => $x < 10.0 ? 7.5 : null);
        $this->assertEqualsWithDelta(7.5, $terrain->highest(5.0, 5.0, 0.3, 10.0), 1e-9);
        $this->assertNull($terrain->highest(15.0, 5.0, 0.3, 10.0));
    }

    public function testNothingAnywhereIsNull(): void
    {
        $this->assertNull((new GroundQuery())->highest(0.0, 0.0, 0.3, 0.0));
    }

    public function testOverlapIgnoresBoxesTheBodyCouldStepOnto(): void
    {
        $q = new GroundQuery(self::gridWith([[1, 0.0, 0.0, -5.0, 10.0, 0.3, 5.0], [2, 20.0, 0.0, -5.0, 30.0, 12.0, 5.0]]));

        $this->assertFalse($q->overlapsSolid(5.0, 0.0, 0.0, 0.3, 1.8, 0.65), 'a 0.3 m curb is a step');
        $this->assertTrue($q->overlapsSolid(25.0, 0.0, 0.0, 0.3, 1.8, 0.65), 'inside a building');
        $this->assertFalse($q->overlapsSolid(25.0, 12.0, 0.0, 0.3, 1.8, 0.65), 'standing on its roof');
        $this->assertFalse($q->overlapsSolid(15.0, 0.0, 0.0, 0.3, 1.8, 0.65), 'beside it');
    }

    public function testPushOutFindsTheNearestFreeStandingSpot(): void
    {
        $q = new GroundQuery(self::gridWith([
            [1, -50.0, -1.0, -50.0, 50.0, 0.0, 50.0],
            [2, 0.0, 0.0, -5.0, 10.0, 12.0, 5.0],
        ]));

        $free = $q->pushOut(5.0, 0.0, 0.0, 0.3, 1.8, 0.65);

        $this->assertNotNull($free);
        $this->assertEqualsWithDelta(0.0, $free[1], 1e-6, 'stands on the ground');
        $this->assertFalse($q->overlapsSolid($free[0], $free[1], $free[2], 0.3, 1.8, 0.65));
        // Nearest side of a 10 x 10 building from its centre is 5 m (+ 0.3 radius, rings of 0.5 m).
        $this->assertLessThanOrEqual(6.5, hypot($free[0] - 5.0, $free[2]));
        $this->assertGreaterThanOrEqual(5.3, hypot($free[0] - 5.0, $free[2]) + 1e-6);
    }

    public function testPushOutIsNullWhenFree(): void
    {
        $q = new GroundQuery(self::gridWith([[1, -50.0, -1.0, -50.0, 50.0, 0.0, 50.0]]));

        $this->assertNull($q->pushOut(5.0, 0.0, 0.0, 0.3, 1.8, 0.65));
    }

    public function testPushOutSkipsCandidatesWithoutGroundAndFailsBeyondTheMaxRadius(): void
    {
        // Only the building: no ground anywhere around it, so no candidate has support.
        $q = new GroundQuery(self::gridWith([[2, 0.0, 0.0, -5.0, 10.0, 12.0, 5.0]]));
        $this->assertNull($q->pushOut(5.0, 3.0, 0.0, 0.3, 1.8, 0.65));

        // Ground exists, but the building is 60 m wide: nothing free within 24 m.
        $wide = new GroundQuery(self::gridWith([[1, -200.0, -1.0, -200.0, 200.0, 0.0, 200.0], [2, -30.0, 0.0, -30.0, 30.0, 12.0, 30.0]]));
        $this->assertNull($wide->pushOut(0.0, 0.0, 0.0, 0.3, 1.8, 0.65, 24.0));
        $this->assertNotNull($wide->pushOut(0.0, 0.0, 0.0, 0.3, 1.8, 0.65, 40.0));
    }

    public function testPushOutPrefersSupportAtOrBelowTheFeetPlusStepOverALedgeAbove(): void
    {
        // Ground at 0 and a roof at 12 over the building: from inside, the free spot is on the ground, never on the roof.
        $q = new GroundQuery(self::gridWith([
            [1, -50.0, -1.0, -50.0, 50.0, 0.0, 50.0],
            [2, 0.0, 0.0, -5.0, 10.0, 12.0, 5.0],
        ]));

        $free = $q->pushOut(5.0, 4.0, 0.0, 0.3, 1.8, 0.65);

        $this->assertNotNull($free);
        $this->assertEqualsWithDelta(0.0, $free[1], 1e-6);
    }
}
