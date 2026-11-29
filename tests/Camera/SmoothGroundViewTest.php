<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Camera;

use InvalidArgumentException;
use PHPolygon\Camera\SmoothGroundView;
use PHPUnit\Framework\TestCase;

class SmoothGroundViewTest extends TestCase
{
    public function testWithoutElapsedTimeTheViewJumpsToItsGoals(): void
    {
        $view = new SmoothGroundView(40.0);
        $view->zoomTo(10.0);
        $view->centerOn(3.0, -2.0);
        self::assertSame(40.0, $view->zoom());
        self::assertSame(10.0, $view->goalZoom());
        $view->advance(0.0);
        self::assertSame(10.0, $view->zoom());
        self::assertSame([3.0, -2.0], $view->center());
    }

    public function testTheFrameRateDoesNotChangeTheMotion(): void
    {
        $coarse = new SmoothGroundView(40.0);
        $fine = new SmoothGroundView(40.0);
        foreach ([$coarse, $fine] as $view) {
            $view->zoomTo(10.0);
            $view->centerOn(8.0, 4.0);
        }
        for ($i = 0; $i < 6; $i++) {
            $coarse->advance(1.0 / 60.0);
        }
        for ($i = 0; $i < 24; $i++) {
            $fine->advance(1.0 / 240.0);
        }
        self::assertEqualsWithDelta($coarse->zoom(), $fine->zoom(), 1e-9);
        self::assertEqualsWithDelta($coarse->center()[0], $fine->center()[0], 1e-9);
        self::assertEqualsWithDelta($coarse->center()[1], $fine->center()[1], 1e-9);
        self::assertGreaterThan(10.0, $coarse->zoom());
        self::assertLessThan(40.0, $coarse->zoom());
    }

    public function testAnAnchorKeepsItsRelativePlaceThroughoutTheZoom(): void
    {
        $view = new SmoothGroundView(40.0);
        $view->zoomTo(10.0, [20.0, -8.0]);
        for ($i = 0; $i < 200; $i++) {
            $view->advance(1.0 / 60.0);
            [$x, $z] = $view->center();
            // The offset anchor -> centre in zoom units never changes.
            self::assertEqualsWithDelta(-0.5, ($x - 20.0) / $view->zoom(), 1e-9);
            self::assertEqualsWithDelta(0.2, ($z + 8.0) / $view->zoom(), 1e-9);
        }
        self::assertSame(10.0, $view->zoom());
        // The grip is gone once the zoom has arrived.
        $view->centerOn(1.0, 1.0);
        $view->advance(0.0);
        self::assertSame([1.0, 1.0], $view->center());
    }

    public function testPanSnapAndClamp(): void
    {
        $view = new SmoothGroundView(10.0);
        $view->centerOn(100.0, 100.0);
        $view->pan(2.0, 3.0);
        $view->advance(1.0);
        self::assertSame([2.0, 3.0], $view->center());
        $view->snap(5.0, -50.0, 50.0);
        self::assertSame(5.0, $view->goalZoom());
        $view->clamp(-10.0, 10.0, -20.0, 20.0);
        self::assertSame([-10.0, 20.0], $view->center());
        $view->advance(0.0);
        self::assertSame([-10.0, 20.0], $view->center());
    }

    public function testAZoomMustBePositive(): void
    {
        $view = new SmoothGroundView(10.0);
        $this->expectException(InvalidArgumentException::class);
        $view->zoomTo(0.0);
    }
}
