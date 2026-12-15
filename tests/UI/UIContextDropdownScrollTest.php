<?php

declare(strict_types=1);

namespace PHPolygon\Tests\UI;

use PHPolygon\Runtime\Input;
use PHPolygon\UI\UIContext;
use PHPolygon\UI\UIStyle;
use PHPUnit\Framework\TestCase;

/**
 * A long dropdown list must be reachable without a mouse wheel: keyboard /
 * controller navigation and a draggable scrollbar.
 */
final class UIContextDropdownScrollTest extends TestCase
{
    private const UP = 265;
    private const DOWN = 264;
    private const PAGE_UP = 266;
    private const PAGE_DOWN = 267;
    private const HOME = 268;
    private const END = 269;
    private const ENTER = 257;
    private const ESCAPE = 256;

    // Field at (100, 100), 200 wide, 20 high; the list opens below at y 122, 10 rows of 20.
    private const FIELD_X = 100.0;
    private const FIELD_Y = 100.0;
    private const WIDTH = 200.0;
    private const LIST_Y = 122.0;
    private const LIST_H = 200.0;

    private Input $input;
    private RecordingRenderer2D $renderer;
    private UIContext $ui;
    /** @var list<string> */
    private array $options = [];
    private int $selected = 0;

    protected function setUp(): void
    {
        $this->input = new Input();
        $this->renderer = new RecordingRenderer2D(1280, 720);
        $this->ui = new UIContext($this->renderer, $this->input, new UIStyle(fontSize: 10.0, padding: 5.0, itemSpacing: 0.0));
        for ($i = 0; $i < 31; $i++) {
            $this->options[] = 'opt' . $i;
        }
    }

    private function frame(): void
    {
        $this->input->unsuppress();
        $this->renderer->fills = [];
        $this->ui->begin(self::FIELD_X, self::FIELD_Y, 220.0);
        $this->selected = $this->ui->dropdown('dd', $this->options, $this->selected, self::WIDTH, 10);
        $this->ui->end();
        $this->ui->flushOverlays();
        $this->input->endFrame();
    }

    private function openList(): void
    {
        $this->input->handleCursorPosEvent(120.0, 110.0);
        $this->input->handleMouseButtonEvent(0, 1);
        $this->frame();
        $this->input->handleCursorPosEvent(120.0, 110.0);
        $this->input->handleMouseButtonEvent(0, 0);
        $this->frame();
        $this->assertTrue($this->ui->hasOpenDropdown());
        // Park the mouse away from the list so only keys / scrollbar act.
        $this->input->handleCursorPosEvent(900.0, 600.0);
        $this->frame();
    }

    private function tapKey(int $key): void
    {
        $this->input->handleKeyEvent($key, 1);
        $this->frame();
        $this->input->handleKeyEvent($key, 0);
        $this->frame();
    }

    /** @return array{x: float, y: float, w: float, h: float}|null the scrollbar thumb of the last frame */
    private function thumb(): ?array
    {
        foreach ($this->renderer->fills as $f) {
            if ($f['w'] <= 8.0 && $f['h'] >= 20.0 && $f['h'] < self::LIST_H) {
                return $f;
            }
        }
        return null;
    }

    public function testDownArrowReachesTheLastOptionWithoutWheel(): void
    {
        $this->openList();
        for ($i = 0; $i < 40; $i++) {
            $this->tapKey(self::DOWN);
        }
        $this->tapKey(self::ENTER);

        $this->assertSame(30, $this->selected);
        $this->assertFalse($this->ui->hasOpenDropdown());
    }

    public function testUpArrowMovesBackAndStopsAtTheFirstOption(): void
    {
        $this->selected = 12;
        $this->openList();
        $this->tapKey(self::UP);
        $this->tapKey(self::ENTER);
        $this->assertSame(11, $this->selected);

        $this->selected = 2;
        $this->openList();
        for ($i = 0; $i < 10; $i++) {
            $this->tapKey(self::UP);
        }
        $this->tapKey(self::ENTER);
        $this->assertSame(0, $this->selected);
    }

    public function testPageDownAndPageUpMoveByAVisiblePage(): void
    {
        $this->openList();
        $this->tapKey(self::PAGE_DOWN);
        $this->tapKey(self::ENTER);
        $this->assertSame(10, $this->selected);

        $this->openList();
        $this->tapKey(self::PAGE_UP);
        $this->tapKey(self::ENTER);
        $this->assertSame(0, $this->selected);
    }

    public function testHomeAndEndJumpToTheEnds(): void
    {
        $this->openList();
        $this->tapKey(self::END);
        $this->tapKey(self::ENTER);
        $this->assertSame(30, $this->selected);

        $this->openList();
        $this->tapKey(self::HOME);
        $this->tapKey(self::ENTER);
        $this->assertSame(0, $this->selected);
    }

    public function testEscapeClosesWithoutChangingTheSelection(): void
    {
        $this->selected = 4;
        $this->openList();
        $this->tapKey(self::END);
        $this->tapKey(self::ESCAPE);

        $this->assertSame(4, $this->selected);
        $this->assertFalse($this->ui->hasOpenDropdown());
    }

    public function testKeysDoNothingWhileClosed(): void
    {
        $this->frame();
        $this->tapKey(self::END);
        $this->tapKey(self::ENTER);
        $this->assertSame(0, $this->selected);
        $this->assertFalse($this->ui->hasOpenDropdown());
    }

    public function testScrollbarIsDrawnOnlyForLongLists(): void
    {
        $this->openList();
        $this->assertNotNull($this->thumb(), 'a 31-entry list with 10 visible rows shows a scrollbar thumb');

        $this->options = array_slice($this->options, 0, 10);
        $this->frame();
        $this->assertNull($this->thumb(), 'a list that fits shows no scrollbar');
    }

    public function testDraggingTheThumbReachesTheLastOption(): void
    {
        $this->openList();
        $t = $this->thumb();
        $this->assertNotNull($t);
        $x = $t['x'] + $t['w'] / 2;
        $y = $t['y'] + $t['h'] / 2;

        $this->input->handleCursorPosEvent($x, $y);
        $this->input->handleMouseButtonEvent(0, 1);
        $this->frame();
        // Drag far below the list: the offset clamps to the end.
        $this->input->handleCursorPosEvent($x, self::LIST_Y + self::LIST_H + 100.0);
        $this->frame();
        $this->frame();
        $this->input->handleMouseButtonEvent(0, 0);
        $this->frame();

        $this->assertTrue($this->ui->hasOpenDropdown(), 'a scrollbar drag must not close or select');
        $this->assertSame(0, $this->selected);

        // The last row now sits at the bottom of the list: click it.
        $rowY = self::LIST_Y + self::LIST_H - 10.0;
        $this->input->handleCursorPosEvent(150.0, $rowY);
        $this->input->handleMouseButtonEvent(0, 1);
        $this->frame();
        $this->input->handleMouseButtonEvent(0, 0);
        $this->frame();

        $this->assertSame(30, $this->selected);
    }

    public function testClickingTheTrackBelowTheThumbScrollsAPageAndKeepsTheListOpen(): void
    {
        $this->openList();
        $t = $this->thumb();
        $this->assertNotNull($t);
        $before = $t['y'];
        $x = $t['x'] + $t['w'] / 2;

        $this->input->handleCursorPosEvent($x, self::LIST_Y + self::LIST_H - 3.0);
        $this->input->handleMouseButtonEvent(0, 1);
        $this->frame();
        $this->input->handleMouseButtonEvent(0, 0);
        $this->frame();

        $this->assertTrue($this->ui->hasOpenDropdown());
        $this->assertSame(0, $this->selected, 'a track click scrolls, it does not select');
        $after = $this->thumb();
        $this->assertNotNull($after);
        $this->assertGreaterThan($before, $after['y']);
    }

    public function testMouseWheelStillScrollsOneRowPerNotch(): void
    {
        $this->openList();
        $before = $this->thumb();
        $this->input->handleCursorPosEvent(150.0, 150.0);
        $this->input->handleScrollEvent(0.0, -1.0);
        $this->frame();
        $after = $this->thumb();
        $this->assertNotNull($before);
        $this->assertNotNull($after);
        $this->assertGreaterThan($before['y'], $after['y']);
    }
}
