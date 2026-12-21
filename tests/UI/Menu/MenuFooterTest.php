<?php

declare(strict_types=1);

namespace PHPolygon\Tests\UI\Menu;

use PHPolygon\Math\Rect;
use PHPolygon\Rendering\Color;
use PHPolygon\UI\Menu\Menu;
use PHPolygon\UI\Menu\MenuFooter;
use PHPolygon\UI\Menu\MenuInputDevice;
use PHPolygon\UI\Menu\MenuInsets;
use PHPolygon\UI\Menu\MenuItem;
use PHPolygon\UI\Menu\MenuLayout;
use PHPolygon\UI\Menu\MenuLegendEntry;
use PHPolygon\UI\Menu\MenuRenderer;
use PHPolygon\UI\Menu\MenuStyle;
use PHPUnit\Framework\TestCase;

final class MenuFooterTest extends TestCase
{
    /** @param list<MenuLegendEntry> $legend */
    private function menu(array $legend, string $info = 'v0.1.0', ?MenuFooter $footer = null): Menu
    {
        $menu = new Menu('m', [MenuItem::action('a', 'A')]);
        $menu->footer = $footer ?? new MenuFooter($legend, $info);

        return $menu;
    }

    /** @return list<MenuLegendEntry> */
    private function legend(string $suffix = ''): array
    {
        return [
            new MenuLegendEntry('Up/Down', 'Select' . $suffix),
            new MenuLegendEntry('Enter', 'Confirm' . $suffix),
            new MenuLegendEntry('Tab', 'Language' . $suffix),
        ];
    }

    public function testNoFooterMeansNoBars(): void
    {
        $layout = MenuLayout::compute(new LoggingRenderer2D(1280, 720), new Menu('m', [MenuItem::action('a', 'A')]), new MenuStyle());
        self::assertNull($layout->bars);
    }

    public function testLegendOnTheLeftInfoOnTheRightOnOneLine(): void
    {
        $style = new MenuStyle(margin: 40.0);
        $bars = MenuLayout::compute(new LoggingRenderer2D(1280, 720), $this->menu($this->legend()), $style)->bars;
        self::assertNotNull($bars);
        self::assertCount(3, $bars->legend);
        self::assertSame(40.0, $bars->legend[0]['cap']->x);
        // Entries run left to right without overlap.
        self::assertGreaterThan($bars->legend[0]['cap']->x, $bars->legend[1]['cap']->x);
        self::assertSame(1280.0 - 40.0, $bars->infoRight);
        self::assertSame(['v0.1.0'], $bars->infoLines);
        // All on the same footer line, near the bottom edge.
        self::assertEqualsWithDelta($bars->legend[0]['cap']->y, $bars->legend[2]['cap']->y, 0.001);
        self::assertLessThan(720.0, $bars->legend[0]['cap']->bottom());
        self::assertGreaterThan(720.0 - 24.0 - 60.0, $bars->legend[0]['cap']->y);
    }

    public function testBottomEdgeFollowsTheSafeInsetsAndBarMargin(): void
    {
        $plain = MenuLayout::compute(new LoggingRenderer2D(1280, 720), $this->menu($this->legend()), new MenuStyle())->bars;
        $inset = MenuLayout::compute(new LoggingRenderer2D(1280, 720), $this->menu($this->legend()), new MenuStyle(safeInsets: new MenuInsets(bottom: 30.0, left: 20.0)))->bars;
        self::assertNotNull($plain);
        self::assertNotNull($inset);
        self::assertEqualsWithDelta($plain->legend[0]['cap']->y - 30.0, $inset->legend[0]['cap']->y, 0.001);
        self::assertSame($plain->legend[0]['cap']->x + 20.0, $inset->legend[0]['cap']->x);
    }

    public function testLongerLanguageWrapsTheLegendAndMovesInfoToItsOwnLineWithoutOverlap(): void
    {
        $style = new MenuStyle(margin: 30.0);
        $short = MenuLayout::compute(new LoggingRenderer2D(800, 600), $this->menu($this->legend()), $style)->bars;
        $long = MenuLayout::compute(
            new LoggingRenderer2D(800, 600),
            $this->menu($this->legend(' with a good deal more words in this language'), 'Version 12.345.678 (build 99999)'),
            $style,
        )->bars;
        self::assertNotNull($short);
        self::assertNotNull($long);

        // Grew upwards: the first legend line sits higher than in the short language.
        self::assertLessThan($short->legend[0]['cap']->y, $long->legend[0]['cap']->y);
        self::assertGreaterThan(1, count(array_unique(array_map(static fn(array $e): float => $e['cap']->y, $long->legend))));

        // Nothing is cut: the wrapped lines still spell the text, nothing left the usable width.
        foreach ($long->legend as $i => $entry) {
            self::assertSame(
                $this->legend(' with a good deal more words in this language')[$i]->action,
                implode(' ', array_map('trim', $entry['lines'])),
            );
            self::assertGreaterThanOrEqual(30.0, $entry['cap']->x);
            foreach ($entry['lines'] as $line) {
                self::assertLessThanOrEqual(800.0 - 30.0 + 0.001, $entry['x'] + strlen($line) * 16.0 * 0.6);
            }
        }
        // No two legend caps overlap.
        $rects = array_map(static fn(array $e): Rect => $e['cap'], $long->legend);
        foreach ($rects as $i => $a) {
            foreach ($rects as $j => $b) {
                if ($i < $j) {
                    self::assertFalse($a->x < $b->right() && $b->x < $a->right() && $a->y < $b->bottom() && $b->y < $a->bottom(), "caps $i and $j overlap");
                }
            }
        }
        // The info text is right aligned and below or beside nothing it could overlap.
        self::assertSame(800.0 - 30.0, $long->infoRight);
        $lastCap = end($rects);
        self::assertTrue($long->infoY >= $lastCap->bottom() - 0.001 || $long->infoY + $long->lineHeight <= $lastCap->y + 0.001 || $lastCap->right() + 12.0 <= $long->infoRight - strlen($long->infoLines[0]) * 16.0 * 0.6);
    }

    public function testPanelMovesUpOutOfTheWayOfAFooterItWouldRunInto(): void
    {
        $items = [];
        for ($i = 0; $i < 6; $i++) {
            $items[] = MenuItem::action("i$i", "Item $i");
        }
        $menu = new Menu('m', $items);
        $style = new MenuStyle();
        $without = MenuLayout::compute(new LoggingRenderer2D(1280, 480), $menu, $style);
        $menu->footer = new MenuFooter($this->legend(), 'v1');
        $with = MenuLayout::compute(new LoggingRenderer2D(1280, 480), $menu, $style);
        self::assertNotNull($with->bars);
        self::assertNotNull($with->bars->footerTop);
        self::assertGreaterThan($with->panel->bottom(), $with->bars->footerTop);
        self::assertLessThan($without->panel->y, $with->panel->y);

        // On a screen with room the panel stays where it was.
        $tall = new Menu('m', [MenuItem::action('a', 'A')]);
        $a = MenuLayout::compute(new LoggingRenderer2D(1280, 900), $tall, $style);
        $tall->footer = new MenuFooter($this->legend(), 'v1');
        $b = MenuLayout::compute(new LoggingRenderer2D(1280, 900), $tall, $style);
        self::assertEquals($a->panel, $b->panel);
    }

    public function testPadLegendIsUsedWhilePadIsTheLastDevice(): void
    {
        $footer = new MenuFooter($this->legend(), '', [new MenuLegendEntry('A', 'Confirm'), new MenuLegendEntry('B', 'Back')]);
        $menu = $this->menu([], footer: $footer);
        $keyboard = MenuLayout::compute(new LoggingRenderer2D(1280, 720), $menu, new MenuStyle(), MenuInputDevice::Keyboard)->bars;
        $pad = MenuLayout::compute(new LoggingRenderer2D(1280, 720), $menu, new MenuStyle(), MenuInputDevice::Pad)->bars;
        self::assertNotNull($keyboard);
        self::assertNotNull($pad);
        self::assertCount(3, $keyboard->legend);
        self::assertCount(2, $pad->legend);
        self::assertSame('A', $pad->legend[0]['key']);

        // A footer without a pad legend keeps the keyboard one.
        $same = MenuLayout::compute(new LoggingRenderer2D(1280, 720), $this->menu($this->legend()), new MenuStyle(), MenuInputDevice::Pad)->bars;
        self::assertNotNull($same);
        self::assertCount(3, $same->legend);
    }

    public function testTextsGoThroughTheTranslatorAndTheFooterIsDrawn(): void
    {
        $menu = new Menu('m', [MenuItem::action('a', 'A')], translate: static fn(string $k): string => '<' . $k . '>');
        $menu->footer = new MenuFooter([new MenuLegendEntry('k.enter', 'k.confirm')], 'k.version');
        $renderer = new LoggingRenderer2D(1280, 720);
        $style = new MenuStyle(footerColor: Color::rgba(9, 9, 9), footerKeyColor: Color::rgba(8, 8, 8));
        MenuRenderer::draw($renderer, $menu, $style);
        $joined = implode("\n", $renderer->of('text'));
        self::assertStringContainsString('"<k.enter>"', $joined);
        self::assertStringContainsString('"<k.confirm>"', $joined);
        self::assertStringContainsString('"<k.version>"', $joined);
        // The key cap is an outline in the key colour.
        self::assertNotEmpty(array_filter($renderer->of('roundedOutline'), static fn(string $l): bool => str_contains($l, '#0.031,0.031,0.031')));
    }

    public function testFooterBackingReachesTheScreenEdgesEvenWithInsets(): void
    {
        $style = new MenuStyle(safeInsets: new MenuInsets(left: 40.0, right: 60.0, bottom: 30.0), footerBackColor: Color::rgba(1, 1, 1, 200));
        $bars = MenuLayout::compute(new LoggingRenderer2D(1280, 720), $this->menu($this->legend()), $style)->bars;
        self::assertNotNull($bars);
        self::assertNotNull($bars->strip);
        self::assertSame(0.0, $bars->strip->x);
        self::assertSame(1280.0, $bars->strip->width);
        self::assertSame(720.0, $bars->strip->bottom());
        // The content still keeps to the insets.
        self::assertGreaterThanOrEqual(40.0, $bars->legend[0]['cap']->x);
        self::assertSame(1280.0 - 60.0 - 64.0, $bars->infoRight);
    }

    public function testFooterBackFillIsDrawnOnlyWhenAsked(): void
    {
        $menu = $this->menu($this->legend());
        $with = new LoggingRenderer2D(1280, 720);
        MenuRenderer::draw($with, $menu, new MenuStyle(footerBackColor: Color::rgba(1, 1, 1, 200)));
        $without = new LoggingRenderer2D(1280, 720);
        MenuRenderer::draw($without, $menu, new MenuStyle());
        self::assertCount(count($without->of('rect')) + 1, $with->of('rect'));
    }
}
