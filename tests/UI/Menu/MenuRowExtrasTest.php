<?php

declare(strict_types=1);

namespace PHPolygon\Tests\UI\Menu;

use PHPolygon\Rendering\Color;
use PHPolygon\UI\Menu\Menu;
use PHPolygon\UI\Menu\MenuItem;
use PHPolygon\UI\Menu\MenuLayout;
use PHPolygon\UI\Menu\MenuRenderer;
use PHPolygon\UI\Menu\MenuRowDetail;
use PHPolygon\UI\Menu\MenuStyle;
use PHPUnit\Framework\TestCase;

final class MenuRowExtrasTest extends TestCase
{
    private function layout(Menu $menu, ?MenuStyle $style = null, int $w = 1280): MenuLayout
    {
        return MenuLayout::compute(new LoggingRenderer2D($w, 720), $menu, $style ?? new MenuStyle());
    }

    public function testPlainRowsKeepTheirHeightAndHaveNoDetail(): void
    {
        $menu = new Menu('m', [MenuItem::action('a', 'A'), MenuItem::action('b', 'B')]);
        $layout = $this->layout($menu);
        self::assertSame([], $layout->details);
        self::assertSame([], $layout->badges);
        self::assertSame(52.0, $layout->rows[0]->height);
    }

    public function testHintMakesTheRowTallerAndIsDrawnBelowTheLabel(): void
    {
        $menu = new Menu('m', [
            MenuItem::action('plain', 'Plain'),
            MenuItem::action('slot', 'Slot 2')->withHint('level 3, 14 of 20 items, 02.12.'),
        ]);
        $renderer = new LoggingRenderer2D(1280, 720);
        $layout = MenuRenderer::draw($renderer, $menu, new MenuStyle());
        self::assertGreaterThan($layout->rows[0]->height, $layout->rows[1]->height);

        $detail = $layout->details[1];
        self::assertSame(['Slot 2'], $detail->labelLines);
        self::assertSame(['level 3, 14 of 20 items, 02.12.'], $detail->hintLines);
        // Label first, hint below it, both inside the row.
        $texts = $renderer->of('text');
        $label = self::findText($texts, 'Slot 2');
        $hint = self::findText($texts, 'level 3');
        self::assertLessThan($hint['y'], $label['y']);
        self::assertGreaterThan($layout->rows[1]->y, $label['y']);
        self::assertLessThan($layout->rows[1]->bottom(), $hint['y']);
        // Rows below keep their order: the panel grew by the extra height.
        self::assertSame($layout->rows[0]->bottom() + 6.0, $layout->rows[1]->y);
    }

    public function testLongHintWrapsAndGrowsTheRowInsteadOfRunningIntoTheValue(): void
    {
        $long = str_repeat('longer language needs more room ', 6);
        $menu = new Menu('m', [MenuItem::choice('c', 'Quality', ['a', 'b'], 'a')->withHint($long)]);
        $layout = $this->layout($menu);
        $detail = $layout->details[0];
        self::assertGreaterThan(2, count($detail->hintLines));
        self::assertGreaterThan(52.0, $layout->rows[0]->height);

        // Every line fits the room that is left of the value (0.6 * size per byte in the test renderer).
        $style = new MenuStyle();
        $valueW = strlen('< a >') * $style->textSize * 0.6;
        $room = $layout->rows[0]->width - $style->padding - 12.0 - $valueW - 8.0;
        foreach ($detail->hintLines as $line) {
            self::assertLessThanOrEqual($room + 0.001, strlen($line) * $style->effectiveHintSize() * 0.6);
        }
        self::assertSame(trim(preg_replace('/\s+/', ' ', $long) ?? ''), trim(implode(' ', array_map('trim', $detail->hintLines))));
    }

    public function testBadgeSitsAtTheRightEndBesideTheSecondaryButton(): void
    {
        $menu = new Menu('m', [
            MenuItem::action('mp', 'Multiplayer', enabled: false)->withBadge('soon'),
            MenuItem::action('slot', 'Slot')->withBadge('new')->withSecondary('Delete'),
        ]);
        $layout = $this->layout($menu);
        $row = $layout->rows[0];
        $badge = $layout->badges[0];
        // Half the panel padding in from the right edge of the row.
        self::assertEqualsWithDelta($row->right() - 14.0, $badge->right(), 0.001);
        self::assertGreaterThan($row->y, $badge->y);
        self::assertLessThan($row->bottom(), $badge->bottom());

        $button = $layout->secondary[1];
        self::assertEqualsWithDelta($button->x - 8.0, $layout->badges[1]->right(), 0.001);
    }

    public function testDisabledReasonIsShownInsteadOfTheHintOnlyWhileDisabled(): void
    {
        $menu = new Menu('m', [
            MenuItem::action('load', 'Load', enabled: false)->withHint('pick a slot')->withDisabledReason('no saved game'),
        ]);
        $renderer = new LoggingRenderer2D(1280, 720);
        $style = new MenuStyle();
        MenuRenderer::draw($renderer, $menu, $style);
        $texts = $renderer->of('text');
        self::assertCount(1, array_filter($texts, static fn(string $t): bool => str_contains($t, 'no saved game')));
        self::assertCount(0, array_filter($texts, static fn(string $t): bool => str_contains($t, 'pick a slot')));
        // The reason is readable: hint colour, not the dimmed disabled colour.
        $reason = self::findText($texts, 'no saved game');
        self::assertSame(self::colorOf($style->hintColor), $reason['color']);

        $menu->setEnabled('load', true);
        $again = new LoggingRenderer2D(1280, 720);
        MenuRenderer::draw($again, $menu, $style);
        self::assertCount(1, array_filter($again->of('text'), static fn(string $t): bool => str_contains($t, 'pick a slot')));
    }

    public function testDisabledRowKeepsItsStrikeThroughNextToTheReason(): void
    {
        $menu = new Menu('m', [MenuItem::action('x', 'Locked', enabled: false)->withDisabledReason('why')]);
        $renderer = new LoggingRenderer2D(1280, 720);
        MenuRenderer::draw($renderer, $menu, new MenuStyle(strikeDisabled: true));
        self::assertCount(1, $renderer->of('line'));
    }

    public function testTextsAreTranslated(): void
    {
        $menu = new Menu('m', [MenuItem::action('mp', 'row.mp')->withBadge('badge.soon')->withHint('row.hint')], translate: static fn(string $k): string => strtoupper($k));
        $renderer = new LoggingRenderer2D(1280, 720);
        MenuRenderer::draw($renderer, $menu, new MenuStyle());
        $joined = implode("\n", $renderer->of('text'));
        self::assertStringContainsString('"BADGE.SOON"', $joined);
        self::assertStringContainsString('"ROW.HINT"', $joined);
        self::assertStringContainsString('"ROW.MP"', $joined);
    }

    public function testFocusedRowDrawsItsHintInTheFocusTextColour(): void
    {
        $menu = new Menu('m', [MenuItem::action('a', 'A')->withHint('hint text')]);
        $style = new MenuStyle(focusTextColor: Color::rgba(1, 2, 3), hintColor: Color::rgba(200, 200, 10));
        $renderer = new LoggingRenderer2D(1280, 720);
        MenuRenderer::draw($renderer, $menu, $style);
        self::assertSame(self::colorOf($style->focusTextColor), self::findText($renderer->of('text'), 'hint text')['color']);
    }

    public function testDefaultPaletteKeepsTheNewTextReadable(): void
    {
        $report = (new MenuStyle())->readability();
        foreach (['title', 'text', 'body', 'value', 'hint', 'badge', 'secondary', 'confirm', 'danger', 'focus', 'footer', 'footerKey'] as $name) {
            self::assertGreaterThanOrEqual(4.5, $report[$name], $name);
        }
    }

    public function testReadabilityFlagsAPoorPalette(): void
    {
        $style = new MenuStyle(panelColor: Color::rgba(20, 20, 20), hintColor: Color::rgba(50, 50, 50));
        self::assertLessThan(4.5, $style->readability()['hint']);
    }

    public function testRowDetailHeightAddsLinesAndGap(): void
    {
        $detail = new MenuRowDetail(['a', 'b'], ['c'], 30.0, 20.0);
        self::assertSame(60.0 + MenuRowDetail::HINT_GAP + 20.0, $detail->contentHeight());
        self::assertSame(60.0, (new MenuRowDetail(['a', 'b'], [], 30.0, 20.0))->contentHeight());
    }

    /**
     * @param list<string> $texts
     * @return array{text: string, x: float, y: float, color: string}
     */
    private static function findText(array $texts, string $contains): array
    {
        foreach ($texts as $line) {
            if (str_contains($line, $contains) && preg_match('/^text "(.*)" (\S+) (\S+) (\S+) (#\S+)$/', $line, $m) === 1) {
                return ['text' => $m[1], 'x' => (float) $m[2], 'y' => (float) $m[3], 'color' => $m[5]];
            }
        }
        self::fail("not drawn: $contains");
    }

    private static function colorOf(Color $c): string
    {
        $n = static fn(float $v): string => rtrim(rtrim(number_format($v, 3, '.', ''), '0'), '.');

        return sprintf('#%s,%s,%s,%s', $n($c->r), $n($c->g), $n($c->b), $n($c->a));
    }
}
