<?php

declare(strict_types=1);

namespace PHPolygon\Tests\UI\Menu;

use PHPolygon\Rendering\NullRenderer2D;
use PHPolygon\UI\Menu\Menu;
use PHPolygon\UI\Menu\MenuAnchor;
use PHPolygon\UI\Menu\MenuInsets;
use PHPolygon\UI\Menu\MenuItem;
use PHPolygon\UI\Menu\MenuLayout;
use PHPolygon\UI\Menu\MenuPlacement;
use PHPolygon\UI\Menu\MenuStyle;
use PHPUnit\Framework\TestCase;

final class MenuAnchorTest extends TestCase
{
    private function menu(): Menu
    {
        return new Menu('m', [MenuItem::action('a', 'A'), MenuItem::action('b', 'B')], title: 'T');
    }

    private function panel(MenuStyle $style, ?Menu $menu = null, int $w = 1280, int $h = 720): \PHPolygon\Math\Rect
    {
        return MenuLayout::compute(new NullRenderer2D($w, $h), $menu ?? $this->menu(), $style)->panel;
    }

    public function testAnchorCentreEqualsThePlainCentredPanel(): void
    {
        $plain = $this->panel(new MenuStyle());
        $anchored = $this->panel(new MenuStyle(anchor: MenuAnchor::center()));
        self::assertEquals($plain, $anchored);
    }

    public function testAnchorLeftEqualsPlacementLeftHorizontally(): void
    {
        $left = $this->panel(new MenuStyle(placement: MenuPlacement::Left));
        $anchored = $this->panel(new MenuStyle(anchor: MenuAnchor::left()));
        self::assertSame($left->x, $anchored->x);
        self::assertSame($left->y, $anchored->y);
    }

    public function testCornersAndOffsets(): void
    {
        $style = new MenuStyle(margin: 40.0);
        $panel = $this->panel(new MenuStyle(margin: 40.0, anchor: new MenuAnchor(1.0, 0.0)));
        self::assertSame(1280.0 - 40.0 - $panel->width, $panel->x);
        self::assertSame(40.0, $panel->y);

        $bottomLeft = $this->panel(new MenuStyle(margin: 40.0, anchor: new MenuAnchor(0.0, 1.0)));
        self::assertSame(40.0, $bottomLeft->x);
        self::assertSame(720.0 - 40.0 - $bottomLeft->height, $bottomLeft->y);

        $shifted = $this->panel(new MenuStyle(margin: 40.0, anchor: MenuAnchor::center(30.0, -20.0)));
        $centred = $this->panel($style);
        self::assertSame($centred->x + 30.0, $shifted->x);
        self::assertSame($centred->y - 20.0, $shifted->y);
    }

    public function testMenuAnchorOverridesTheStyleAnchor(): void
    {
        $menu = $this->menu();
        $menu->anchor = MenuAnchor::right(0.0);
        $panel = $this->panel(new MenuStyle(margin: 32.0, anchor: MenuAnchor::left(1.0)), $menu);
        self::assertSame(1280.0 - 32.0 - $panel->width, $panel->x);
        self::assertSame(32.0, $panel->y);
    }

    public function testSafeInsetsShrinkTheUsableScreen(): void
    {
        $insets = new MenuInsets(top: 50.0, right: 90.0, bottom: 30.0, left: 70.0);
        $style = new MenuStyle(margin: 20.0, anchor: new MenuAnchor(1.0, 1.0), safeInsets: $insets);
        $panel = $this->panel($style);
        self::assertSame(1280.0 - 90.0 - 20.0 - $panel->width, $panel->x);
        self::assertSame(720.0 - 30.0 - 20.0 - $panel->height, $panel->y);

        $topLeft = $this->panel(new MenuStyle(margin: 20.0, anchor: new MenuAnchor(0.0, 0.0), safeInsets: $insets));
        self::assertSame(70.0 + 20.0, $topLeft->x);
        self::assertSame(50.0 + 20.0, $topLeft->y);
    }

    public function testInsetsAlsoMoveThePlainPlacements(): void
    {
        $insets = MenuInsets::uniform(40.0);
        $left = $this->panel(new MenuStyle(placement: MenuPlacement::Left, safeInsets: $insets));
        self::assertSame(40.0 + 64.0, $left->x);
        $centred = $this->panel(new MenuStyle(safeInsets: new MenuInsets(left: 100.0)));
        self::assertSame(round(100.0 + (1180.0 - $centred->width) / 2.0), $centred->x);
    }

    public function testPanelStaysInsideTheUsableScreenWhenItFits(): void
    {
        // A huge negative offset would push it out; it is held at the edge.
        $panel = $this->panel(new MenuStyle(anchor: MenuAnchor::center(-5000.0, 5000.0)));
        self::assertSame(0.0, $panel->x);
        self::assertSame(720.0 - $panel->height, $panel->y);
    }

    public function testPanelWidthRespectsTheInsets(): void
    {
        $narrow = $this->panel(new MenuStyle(panelWidth: 900.0, margin: 10.0, safeInsets: MenuInsets::uniform(200.0)), null, 800, 600);
        self::assertSame(800.0 - 400.0 - 20.0, $narrow->width);
    }
}
