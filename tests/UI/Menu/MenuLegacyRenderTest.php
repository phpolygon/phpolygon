<?php

declare(strict_types=1);

namespace PHPolygon\Tests\UI\Menu;

use PHPolygon\Rendering\Color;
use PHPolygon\UI\Menu\ConfirmDialog;
use PHPolygon\UI\Menu\Menu;
use PHPolygon\UI\Menu\MenuItem;
use PHPolygon\UI\Menu\MenuPlacement;
use PHPolygon\UI\Menu\MenuRenderer;
use PHPolygon\UI\Menu\MenuRole;
use PHPolygon\UI\Menu\MenuStack;
use PHPolygon\UI\Menu\MenuStyle;
use PHPUnit\Framework\TestCase;

/**
 * Menus that use none of the newer options draw exactly what they drew before them. The fixture
 * `fixtures/legacy-menu-draws.json` was recorded from the kit as of v0.185.0 (before the main-menu
 * options); regenerate it only for a deliberate change of the legacy look
 * (`PHPOLYGON_RECORD_MENU_FIXTURE=1 vendor/bin/phpunit tests/UI/Menu/MenuLegacyRenderTest.php`).
 */
final class MenuLegacyRenderTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/fixtures/legacy-menu-draws.json';

    /** @return array<string, list<string>> */
    private function scenes(): array
    {
        $translate = static fn(string $k): string => ['menu.play' => 'Play', 'menu.title' => 'Title'][$k] ?? $k;
        $main = new Menu('main', [
            MenuItem::action('play', 'menu.play'),
            MenuItem::toggle('fx', 'Effects', true),
            MenuItem::choice('lang', 'Language', ['en', 'de'], 'de', null, ['en' => 'English', 'de' => 'Deutsch']),
            MenuItem::action('locked', 'Locked', enabled: false),
            MenuItem::action('del', 'Erase')->withRole(MenuRole::Danger)->withSecondary('Delete'),
        ], 'menu.title', 'A short body text that wraps over more than one line of the panel, to measure it.', translate: $translate);
        $styles = [
            'centered' => new MenuStyle(fontId: 'ui'),
            'left-struck' => new MenuStyle(fontId: 'ui', placement: MenuPlacement::Left, strikeDisabled: true, panelWidth: 440.0),
        ];

        $out = [];
        foreach ($styles as $name => $style) {
            foreach ([[1280, 720], [800, 600]] as [$w, $h]) {
                $renderer = new LoggingRenderer2D($w, $h);
                MenuRenderer::draw($renderer, $main, $style);
                $out["$name-{$w}x{$h}"] = $renderer->log;
            }
        }

        $stack = new MenuStack();
        $dialogRenderer = new LoggingRenderer2D(1280, 720);
        $dialog = ConfirmDialog::push($stack, 'Quit?', 'Unsaved progress is lost.', 'Quit', 'Stay', confirmRole: MenuRole::Danger);
        MenuRenderer::draw($dialogRenderer, $dialog, new MenuStyle());
        $out['dialog'] = $dialogRenderer->log;

        $main->select('del');
        $focused = new LoggingRenderer2D(1280, 720);
        MenuRenderer::draw($focused, $main, new MenuStyle(accentColor: Color::rgba(250, 200, 20)));
        $out['focused-danger'] = $focused->log;

        return $out;
    }

    public function testLegacyMenusDrawExactlyAsBefore(): void
    {
        $scenes = $this->scenes();
        if (getenv('PHPOLYGON_RECORD_MENU_FIXTURE') === '1') {
            @mkdir(dirname(self::FIXTURE), 0777, true);
            file_put_contents(self::FIXTURE, json_encode($scenes, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            self::markTestSkipped('fixture recorded');
        }
        $expected = json_decode((string) file_get_contents(self::FIXTURE), true);
        self::assertIsArray($expected);
        foreach ($scenes as $name => $log) {
            self::assertSame($expected[$name] ?? null, $log, "scene $name changed");
        }
        self::assertSame(array_keys($expected), array_keys($scenes));
    }
}
