<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Math;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\PlaneGrid;
use PHPolygon\Math\ScreenPointUnprojector;
use PHPolygon\Math\Vec2;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\ScreenProjection;

final class PlaneGridTest extends TestCase
{
    private Mat4 $view;
    private Mat4 $projection;

    protected function setUp(): void
    {
        $this->view = Mat4::lookAt(new Vec3(8.0, 20.0, 24.0), new Vec3(4.0, 0.0, 0.0), new Vec3(0.0, 1.0, 0.0));
        $this->projection = Mat4::perspective(0.9, 800 / 600, 0.5, 200.0);
    }

    private function turned(): PlaneGrid
    {
        // Turned by half a turn, raised, off the origin.
        return new PlaneGrid(new Vec3(10.0, 3.0, 5.0), 2.0, 4, 3, new Vec3(-1.0, 0.0, 0.0), new Vec3(0.0, 0.0, -1.0));
    }

    private function screen(Vec3 $world): Vec2
    {
        $point = ScreenProjection::worldToScreen($world, $this->projection->multiply($this->view), 800.0, 600.0, INF);
        self::assertNotNull($point);

        return new Vec2($point->x, $point->y);
    }

    public function testWorldAndLocalAreInverse(): void
    {
        $grid = $this->turned();
        $world = $grid->world(1.5, 2.25, 0.5);
        self::assertEqualsWithDelta(7.0, $world->x, 1e-9);
        self::assertEqualsWithDelta(3.5, $world->y, 1e-9);
        self::assertEqualsWithDelta(0.5, $world->z, 1e-9);
        [$x, $z] = $grid->local($world);
        self::assertEqualsWithDelta(1.5, $x, 1e-9);
        self::assertEqualsWithDelta(2.25, $z, 1e-9);
    }

    public function testPicksEveryCellThroughACamera(): void
    {
        $grid = $this->turned();
        $unprojector = new ScreenPointUnprojector($this->view, $this->projection, 800, 600);
        for ($x = 0; $x < 4; $x++) {
            for ($z = 0; $z < 3; $z++) {
                $at = $this->screen($grid->world($x + 0.2, $z + 0.8));
                self::assertSame([$x, $z], $grid->cellAt($unprojector, $at->x, $at->y));
                self::assertSame([$x, $z], $grid->nearestCell($unprojector, $at->x, $at->y));
            }
        }
    }

    public function testBesideTheGridThereIsNoCellButANearestOne(): void
    {
        $grid = $this->turned();
        $unprojector = new ScreenPointUnprojector($this->view, $this->projection, 800, 600);
        $at = $this->screen($grid->world(-1.5, 1.5));
        self::assertNull($grid->cellAt($unprojector, $at->x, $at->y));
        self::assertSame([0, 1], $grid->nearestCell($unprojector, $at->x, $at->y));
        $local = $grid->localAt($unprojector, $at->x, $at->y);
        self::assertNotNull($local);
        self::assertEqualsWithDelta(-1.5, $local[0], 1e-4);
        $far = $this->screen($grid->world(5.0, 7.0));
        self::assertSame([3, 2], $grid->nearestCell($unprojector, $far->x, $far->y));
    }

    public function testARayThatMissesThePlaneGivesNull(): void
    {
        $grid = new PlaneGrid(new Vec3(0.0, 0.0, 0.0), 1.0, 2, 2);
        $level = Mat4::lookAt(new Vec3(0.0, 5.0, 5.0), new Vec3(0.0, 5.0, 0.0), new Vec3(0.0, 1.0, 0.0));
        $unprojector = new ScreenPointUnprojector($level, $this->projection, 800, 600);
        self::assertNull($grid->localAt($unprojector, 400.0, 10.0));
        self::assertNull($grid->cellAt($unprojector, 400.0, 10.0));
        self::assertNull($grid->nearestCell($unprojector, 400.0, 10.0));
    }

    public function testContainsIsHalfOpen(): void
    {
        $grid = $this->turned();
        self::assertTrue($grid->contains(0.0, 0.0));
        self::assertFalse($grid->contains(4.0, 0.0));
        self::assertFalse($grid->contains(0.0, 3.0));
        self::assertFalse($grid->contains(-0.001, 0.0));
    }

    public function testAxesMustBeHorizontalUnitVectorsAtARightAngle(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new PlaneGrid(new Vec3(0.0, 0.0, 0.0), 1.0, 2, 2, new Vec3(1.0, 0.0, 0.0), new Vec3(1.0, 0.0, 0.0));
    }
}
