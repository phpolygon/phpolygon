<?php

declare(strict_types=1);

namespace PHPolygon\Tests\UI\Menu;

use PHPolygon\UI\Menu\Menu;
use PHPolygon\UI\Menu\MenuItem;
use PHPolygon\UI\Menu\MenuLayout;
use PHPolygon\UI\Menu\MenuStyle;
use PHPolygon\UI\TextScale;
use PHPUnit\Framework\TestCase;

final class MenuStyleTextScaleTest extends TestCase
{
    public function testFactorOneIsTheSameObject(): void
    {
        $style = new MenuStyle();
        self::assertSame($style, $style->withTextScale(1.0));
        self::assertSame($style, $style->withTextScale(new TextScale(1.0)));
    }

    public function testSizesGrowAndTheOriginalIsUntouched(): void
    {
        $style = new MenuStyle(footerSize: 16.0);
        $big = $style->withTextScale(1.5);
        self::assertNotSame($style, $big);
        self::assertSame(34.0 * 1.5, $big->titleSize);
        self::assertSame(24.0 * 1.5, $big->textSize);
        self::assertSame(20.0 * 1.5, $big->bodySize);
        self::assertSame(52.0 * 1.5, $big->itemHeight);
        self::assertSame(520.0 * 1.5, $big->panelWidth);
        self::assertSame(18.0 * 1.5, $big->effectiveHintSize());
        self::assertSame(16.0 * 1.5, $big->footerSize);
        self::assertSame(24.0, $style->textSize);
        // Spacing and the minimum target do not scale.
        self::assertSame($style->padding, $big->padding);
        self::assertSame($style->itemGap, $big->itemGap);
    }

    public function testTextScaleObjectAndPlainFactorAgreeAndAreClamped(): void
    {
        $style = new MenuStyle();
        self::assertEquals($style->withTextScale(1.25), $style->withTextScale(new TextScale(1.25)));
        $capped = $style->withTextScale(99.0);
        self::assertSame(24.0 * (new TextScale(99.0))->factor, $capped->textSize);
    }

    public function testBiggerTextGrowsRowsThatWrap(): void
    {
        $menu = new Menu('m', [MenuItem::action('a', 'A')->withHint(str_repeat('words ', 12))]);
        $normal = MenuLayout::compute(new LoggingRenderer2D(1280, 720), $menu, new MenuStyle());
        $big = MenuLayout::compute(new LoggingRenderer2D(1280, 720), $menu, (new MenuStyle())->withTextScale(2.0));
        self::assertGreaterThan($normal->rows[0]->height, $big->rows[0]->height);
        self::assertGreaterThan($normal->panel->width, $big->panel->width);
    }
}
