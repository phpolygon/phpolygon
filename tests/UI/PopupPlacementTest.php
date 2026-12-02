<?php

declare(strict_types=1);

namespace PHPolygon\Tests\UI;

use PHPUnit\Framework\TestCase;
use PHPolygon\Math\Rect;
use PHPolygon\UI\PopupPlacement;

class PopupPlacementTest extends TestCase
{
    private function area(): Rect
    {
        return new Rect(0, 0, 800, 600);
    }

    public function testOpensBelowWithRightEdgesFlush(): void
    {
        $p = PopupPlacement::place(new Rect(500, 100, 30, 28), 160, 100, $this->area());

        $this->assertSame(370.0, $p->x);
        $this->assertSame(130.0, $p->y);
        $this->assertSame(100.0, $p->height);
    }

    public function testOpensAboveWhenThereIsNoRoomBelow(): void
    {
        $p = PopupPlacement::place(new Rect(500, 560, 30, 28), 160, 100, $this->area());

        $this->assertSame(458.0, $p->y);
        $this->assertSame(100.0, $p->height);
    }

    public function testStaysInsideTheAreaAtTheLeftEdge(): void
    {
        $p = PopupPlacement::place(new Rect(4, 100, 30, 28), 160, 100, $this->area());

        $this->assertSame(0.0, $p->x);
    }

    public function testShrinksToTheLargerSideWhenNeitherFits(): void
    {
        $p = PopupPlacement::place(new Rect(500, 400, 30, 28), 160, 1000, $this->area());

        $this->assertSame(398.0, $p->height, 'above has more room than below');
        $this->assertSame(0.0, $p->y);
    }

    public function testRespectsAnAreaThatDoesNotStartAtTheOrigin(): void
    {
        $p = PopupPlacement::place(new Rect(210, 310, 30, 28), 160, 100, new Rect(200, 300, 400, 300));

        $this->assertSame(200.0, $p->x);
        $this->assertSame(340.0, $p->y);
    }
}
