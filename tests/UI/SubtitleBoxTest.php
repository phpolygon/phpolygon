<?php

declare(strict_types=1);

namespace PHPolygon\Tests\UI;

use InvalidArgumentException;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\NullRenderer2D;
use PHPolygon\UI\SubtitleBox;
use PHPolygon\UI\TextScale;
use PHPUnit\Framework\TestCase;

/** {@see NullRenderer2D} measures every byte as 0.6 x size, so wrapping is exact. */
final class SubtitleRecordingRenderer2D extends NullRenderer2D
{
    /** @var list<array{text: string, x: float, y: float, size: float, color: Color}> */
    public array $lines = [];

    /** @var list<array{x: float, y: float, w: float, h: float, radius: float, color: Color}> */
    public array $boxes = [];

    public function drawTextCentered(string $text, float $cx, float $cy, float $size, Color $color): void
    {
        $this->lines[] = ['text' => $text, 'x' => $cx, 'y' => $cy, 'size' => $size, 'color' => $color];
    }

    public function drawRect(float $x, float $y, float $w, float $h, Color $color): void
    {
        $this->boxes[] = ['x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'radius' => 0.0, 'color' => $color];
    }

    public function drawRoundedRect(float $x, float $y, float $w, float $h, float $radius, Color $color): void
    {
        $this->boxes[] = ['x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'radius' => $radius, 'color' => $color];
    }

    /** @return list<string> */
    public function texts(): array
    {
        return array_column($this->lines, 'text');
    }
}

final class SubtitleBoxTest extends TestCase
{
    /** 10 px type: a byte is 6 px wide, so a 120 px text column holds 20 of them. */
    private function box(int $maxLines = 2): SubtitleBox
    {
        return new SubtitleBox(
            fontSize: 10.0,
            maxWidth: 140.0,
            widthFraction: 1.0,
            bottomMargin: 30.0,
            maxLines: $maxLines,
            lineSpacing: 1.5,
            padding: 10.0,
            radius: 4.0,
        );
    }

    public function testShortLineSitsCentredOnABackgroundAboveTheBottomMargin(): void
    {
        $renderer = new SubtitleRecordingRenderer2D();

        $this->box()->draw($renderer, 'all clear', 100.0, 50.0, 800.0, 400.0);

        self::assertSame(['all clear'], $renderer->texts());
        $box = $renderer->boxes[0];
        // 9 bytes x 6 px = 54 px, one line of 15 px, 10 px padding all round.
        self::assertEqualsWithDelta(74.0, $box['w'], 1e-9);
        self::assertEqualsWithDelta(35.0, $box['h'], 1e-9);
        self::assertEqualsWithDelta(500.0, $box['x'] + $box['w'] / 2.0, 1e-9);
        self::assertEqualsWithDelta(420.0, $box['y'] + $box['h'], 1e-9);
        self::assertSame(4.0, $box['radius']);
        self::assertEqualsWithDelta(500.0, $renderer->lines[0]['x'], 1e-9);
        self::assertEqualsWithDelta($box['y'] + $box['h'] / 2.0, $renderer->lines[0]['y'], 1e-9);
    }

    public function testLongTextWrapsAndTheBoxGrowsUpwards(): void
    {
        $renderer = new SubtitleRecordingRenderer2D();

        $this->box()->draw($renderer, 'the gate ahead is closed', 0.0, 0.0, 800.0, 400.0);

        self::assertSame(['the gate ahead is', 'closed'], $renderer->texts());
        self::assertEqualsWithDelta(50.0, $renderer->boxes[0]['h'], 1e-9);
        self::assertEqualsWithDelta(370.0, $renderer->boxes[0]['y'] + $renderer->boxes[0]['h'], 1e-9);
        self::assertEqualsWithDelta(15.0, $renderer->lines[1]['y'] - $renderer->lines[0]['y'], 1e-9);
    }

    public function testNarrowAreaNarrowsTheColumn(): void
    {
        $renderer = new SubtitleRecordingRenderer2D();

        $this->box()->draw($renderer, 'the gate ahead', 0.0, 0.0, 80.0, 400.0);

        self::assertSame(['the gate', 'ahead'], $renderer->texts());
        self::assertLessThanOrEqual(80.0, $renderer->boxes[0]['w']);
    }

    public function testTextBeyondTheLineLimitIsShownInPagesByProgress(): void
    {
        $text = 'one two three four five six seven eight nine ten';
        $box = $this->box(maxLines: 1);

        $pages = $box->pages(new SubtitleRecordingRenderer2D(), $text, 800.0);

        self::assertSame([['one two three four'], ['five six seven eight'], ['nine ten']], $pages);
        $shown = static function (float $progress) use ($box, $text): array {
            $renderer = new SubtitleRecordingRenderer2D();
            $box->draw($renderer, $text, 0.0, 0.0, 800.0, 400.0, $progress);

            return $renderer->texts();
        };
        // 18 + 20 + 8 characters: a page holds for its share of the line.
        self::assertSame(['one two three four'], $shown(0.0));
        self::assertSame(['one two three four'], $shown(0.38));
        self::assertSame(['five six seven eight'], $shown(0.40));
        self::assertSame(['nine ten'], $shown(0.90));
        self::assertSame(['nine ten'], $shown(1.0));
    }

    public function testTextScaleEnlargesTypeAndRewraps(): void
    {
        $renderer = new SubtitleRecordingRenderer2D();

        $this->box()->draw($renderer, 'the gate ahead', 0.0, 0.0, 800.0, 400.0, scale: new TextScale(2.0));

        self::assertSame(['the gate', 'ahead'], $renderer->texts());
        self::assertSame(20.0, $renderer->lines[0]['size']);
        self::assertEqualsWithDelta(30.0, $renderer->lines[1]['y'] - $renderer->lines[0]['y'], 1e-9);
    }

    public function testAlphaFadesTextAndBackgroundAndZeroDrawsNothing(): void
    {
        $renderer = new SubtitleRecordingRenderer2D();
        $box = new SubtitleBox(textColor: new Color(1.0, 1.0, 1.0, 1.0), background: new Color(0.0, 0.0, 0.0, 0.8));

        $box->draw($renderer, 'faded', 0.0, 0.0, 800.0, 400.0, alpha: 0.5);

        self::assertEqualsWithDelta(0.5, $renderer->lines[0]['color']->a, 1e-9);
        self::assertEqualsWithDelta(0.4, $renderer->boxes[0]['color']->a, 1e-9);

        $silent = new SubtitleRecordingRenderer2D();
        $box->draw($silent, 'gone', 0.0, 0.0, 800.0, 400.0, alpha: 0.0);
        $box->draw($silent, "  \n ", 0.0, 0.0, 800.0, 400.0);
        self::assertSame([], $silent->lines);
        self::assertSame([], $silent->boxes);
    }

    public function testRejectsAnUnusableShape(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new SubtitleBox(maxLines: 0);
    }
}
