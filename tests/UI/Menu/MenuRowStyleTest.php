<?php

declare(strict_types=1);

namespace PHPolygon\Tests\UI\Menu;

use PHPolygon\Rendering\Color;
use PHPolygon\Tests\UI\RecordingRenderer2D;
use PHPolygon\UI\Menu\ConfirmDialog;
use PHPolygon\UI\Menu\Menu;
use PHPolygon\UI\Menu\MenuItem;
use PHPolygon\UI\Menu\MenuRenderer;
use PHPolygon\UI\Menu\MenuRole;
use PHPolygon\UI\Menu\MenuStack;
use PHPolygon\UI\Menu\MenuStyle;
use PHPUnit\Framework\TestCase;

final class MenuRowStyleTest extends TestCase
{
    private function menu(): Menu
    {
        return new Menu('m', [
            MenuItem::action('go', 'Go')->withRole(MenuRole::Confirm),
            MenuItem::action('off', 'Locked', enabled: false)->withRole(MenuRole::Danger),
            MenuItem::action('del', 'Erase')->withRole(MenuRole::Danger),
        ]);
    }

    public function testDisabledRowsAreStruckThroughOnlyWhenTheStyleAsks(): void
    {
        $plain = new RecordingRenderer2D(1280, 720);
        MenuRenderer::draw($plain, $this->menu(), new MenuStyle());
        self::assertSame([], $plain->lines);

        $struck = new RecordingRenderer2D(1280, 720);
        $style = new MenuStyle(strikeDisabled: true);
        $layout = MenuRenderer::draw($struck, $this->menu(), $style);
        self::assertCount(1, $struck->lines);
        $line = $struck->lines[0];
        $row = $layout->rows[1];
        self::assertSame($style->disabledColor, $line['color']);
        self::assertSame($row->y + $row->height / 2.0, $line['from']->y);
        // 6 bytes * 0.6 * textSize in the recording renderer.
        self::assertEqualsWithDelta(6 * 0.6 * $style->textSize, $line['to']->x - $line['from']->x, 0.001);
    }

    public function testFocusedRowFillsWithItsRoleColour(): void
    {
        $confirm = Color::rgba(1, 200, 1);
        $danger = Color::rgba(200, 1, 1);
        $style = new MenuStyle(confirmColor: $confirm, dangerColor: $danger);
        $menu = $this->menu();

        foreach (['go' => $confirm, 'del' => $danger] as $id => $color) {
            $menu->select($id);
            $renderer = new RecordingRenderer2D(1280, 720);
            MenuRenderer::draw($renderer, $menu, $style);
            self::assertCount(1, array_filter($renderer->fills, static fn(array $f): bool => $f['color'] === $color), $id);
        }
    }

    public function testDefaultRoleColoursAreReadable(): void
    {
        $style = new MenuStyle();
        foreach (MenuRole::cases() as $role) {
            self::assertGreaterThanOrEqual(4.5, $style->focusContrast($role), $role->value);
            $text = $style->roleColor($role) ?? $style->textColor;
            self::assertGreaterThanOrEqual(4.5, MenuStyle::contrast($text, $style->panelColor), $role->value);
        }
    }

    public function testConfirmDialogCanMarkTheConfirmRow(): void
    {
        $dialog = ConfirmDialog::push(new MenuStack(), 'Erase?', '', 'Erase', 'Keep', confirmRole: MenuRole::Danger);
        self::assertSame(MenuRole::Danger, $dialog->item('confirm')?->role);
        self::assertSame(MenuRole::Default, $dialog->item('cancel')?->role);
    }
}
