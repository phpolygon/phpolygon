<?php

declare(strict_types=1);

namespace PHPolygon\Tests\UI;

use PHPUnit\Framework\TestCase;
use PHPolygon\Math\Rect;
use PHPolygon\Math\Vec2;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\NullRenderer2D;
use PHPolygon\Testing\ScriptedInput;
use PHPolygon\UI\Accessibility\WidgetAccessibilityMapper;
use PHPolygon\UI\CalloutPlacement;
use PHPolygon\UI\UIStyle;
use PHPolygon\UI\Widget\Callout;
use PHPolygon\UI\Widget\WidgetTree;

final class CalloutTest extends TestCase
{
    private static function free(): Rect
    {
        return new Rect(0.0, 50.0, 800.0, 500.0);
    }

    public function testSitsCentredAboveTheAnchor(): void
    {
        $box = CalloutPlacement::place(new Rect(400.0, 300.0, 0.0, 0.0), 100.0, 40.0, self::free(), 20.0, 10.0);

        self::assertEquals(new Rect(350.0, 240.0, 100.0, 40.0), $box);
    }

    public function testFlipsBelowWhenThereIsNoRoomAbove(): void
    {
        $box = CalloutPlacement::place(new Rect(300.0, 60.0, 100.0, 30.0), 100.0, 40.0, self::free(), 20.0, 10.0);

        self::assertEquals(new Rect(300.0, 100.0, 100.0, 40.0), $box);
    }

    public function testStaysInsideTheFreeArea(): void
    {
        $left = CalloutPlacement::place(new Rect(5.0, 300.0, 0.0, 0.0), 100.0, 40.0, self::free(), 20.0, 10.0);
        $right = CalloutPlacement::place(new Rect(795.0, 300.0, 0.0, 0.0), 100.0, 40.0, self::free(), 20.0, 10.0);
        // An anchor spanning the whole height: neither above nor below fits.
        $tall = CalloutPlacement::place(new Rect(300.0, 55.0, 10.0, 490.0), 100.0, 40.0, self::free(), 20.0, 10.0);

        self::assertSame(0.0, $left->x);
        self::assertSame(700.0, $right->x);
        self::assertSame(510.0, $tall->y);
    }

    private static function renderer(): RecordingTextRenderer
    {
        return new RecordingTextRenderer();
    }

    private static function callout(float $x = 400.0, float $y = 300.0): Callout
    {
        $callout = new Callout();
        $callout->setBounds(new Rect(0.0, 0.0, 800.0, 600.0));
        $callout->free = self::free();
        $callout->anchor = new Rect($x, $y, 0.0, 0.0);
        $callout->lines = ['Title', 'a second, longer line'];
        $callout->fontSize = 10.0;
        $callout->lineAdvance = 15.0;
        $callout->titleFont = 'bold';

        return $callout;
    }

    public function testDrawsABoxFittingItsLines(): void
    {
        $renderer = self::renderer();
        self::callout()->draw($renderer, new UIStyle());

        // 21 characters * 6 + 2 * 8 wide, 2 * 15 + 2 * 4 high, 12 above the point.
        self::assertEquals([[329.0, 250.0, 142.0, 38.0]], $renderer->boxes);
        self::assertSame(0, $renderer->outlines);
        self::assertSame(['Title', 337.0, 261.5, 10.0, 'bold'], $renderer->texts[0]);
        self::assertSame(['a second, longer line', 337.0, 276.5, 10.0, 'default'], $renderer->texts[1]);
        self::assertSame('default', $renderer->font);
    }

    public function testCentredTextAndOutline(): void
    {
        $renderer = self::renderer();
        $callout = self::callout();
        $callout->align = 'center';
        $callout->outlineColor = new Color(1.0, 0.0, 0.0);
        $callout->draw($renderer, new UIStyle());

        self::assertSame(1, $renderer->outlines);
        self::assertSame(400.0, $renderer->texts[0][1]);
    }

    public function testTooWideLinesAreSetSmaller(): void
    {
        $renderer = self::renderer();
        $callout = self::callout(50.0, 300.0);
        $callout->free = new Rect(0.0, 0.0, 100.0, 600.0);
        $callout->draw($renderer, new UIStyle());

        self::assertSame(100.0, $renderer->boxes[0][2]);
        self::assertSame(10.0, $renderer->texts[0][3]);
        self::assertSame(6.6, $renderer->texts[1][3]);
    }

    public function testHiddenOutsideTheFreeAreaUnlessToldOtherwise(): void
    {
        $callout = self::callout(400.0, 20.0);
        $renderer = self::renderer();
        $callout->draw($renderer, new UIStyle());
        self::assertSame([], $renderer->boxes);
        self::assertFalse($callout->isShown());

        $callout->hideWhenAnchorOutside = false;
        $callout->draw($renderer, new UIStyle());
        self::assertCount(1, $renderer->boxes);
    }

    public function testNothingWithoutAnchorOrLines(): void
    {
        $callout = self::callout();
        $callout->anchor = null;
        self::assertFalse($callout->isShown());
        $callout = self::callout();
        $callout->lines = [];
        self::assertFalse($callout->isShown());
    }

    public function testTheBoundsAreTheFreeAreaByDefault(): void
    {
        $callout = self::callout(400.0, 20.0);
        $callout->free = null;

        self::assertTrue($callout->isShown());
    }

    public function testAScreenReaderGetsTheLinesOnlyWhileShown(): void
    {
        $callout = self::callout();
        $tree = new WidgetTree($callout, new NullRenderer2D(800, 600), new ScriptedInput(), 800.0, 600.0);
        $tree->performLayout();
        $labels = static function () use ($tree): array {
            $nodes = (new WidgetAccessibilityMapper())->map($tree, 'Window')->nodes;

            return array_values(array_column(array_filter($nodes, static fn (array $n): bool => $n['role'] === 'label'), 'label'));
        };
        self::assertSame(['Title, a second, longer line'], $labels());
        $callout->anchor = null;
        self::assertSame([], $labels());
    }

    public function testTakesNoPointerInput(): void
    {
        $callout = self::callout();

        self::assertNull($callout->widgetAt(new Vec2(400.0, 270.0)));
    }
}

final class RecordingTextRenderer extends NullRenderer2D
{
    /** @var list<array{float, float, float, float}> */
    public array $boxes = [];
    /** @var list<array{string, float, float, float, string}> */
    public array $texts = [];
    public int $outlines = 0;
    public string $font = '';

    public function __construct()
    {
        parent::__construct(800, 600);
    }

    public function setFont(string $name): void
    {
        $this->font = $name;
    }

    public function drawRoundedRect(float $x, float $y, float $w, float $h, float $radius, Color $color): void
    {
        $this->boxes[] = [$x, $y, $w, $h];
    }

    public function drawRoundedRectOutline(float $x, float $y, float $w, float $h, float $radius, Color $color, float $lineWidth = 1.0): void
    {
        $this->outlines++;
    }

    public function drawText(string $text, float $x, float $y, float $size, Color $color): void
    {
        $this->texts[] = [$text, $x, $y, $size, $this->font];
    }
}
