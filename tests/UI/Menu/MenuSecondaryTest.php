<?php

declare(strict_types=1);

namespace PHPolygon\Tests\UI\Menu;

use PHPolygon\Testing\ScriptedInput;
use PHPolygon\Tests\UI\RecordingRenderer2D;
use PHPolygon\UI\Menu\Menu;
use PHPolygon\UI\Menu\MenuCommand;
use PHPolygon\UI\Menu\MenuEvent;
use PHPolygon\UI\Menu\MenuEventKind;
use PHPolygon\UI\Menu\MenuInput;
use PHPolygon\UI\Menu\MenuItem;
use PHPolygon\UI\Menu\MenuLayout;
use PHPolygon\UI\Menu\MenuRenderer;
use PHPolygon\UI\Menu\MenuStack;
use PHPolygon\UI\Menu\MenuStyle;
use PHPUnit\Framework\TestCase;

final class MenuSecondaryTest extends TestCase
{
    private const DELETE = 261;

    private ScriptedInput $input;
    private MenuStack $stack;
    private Menu $menu;
    /** @var list<string> */
    private array $log = [];

    protected function setUp(): void
    {
        $this->input = new ScriptedInput();
        $this->stack = new MenuStack();
        $this->log = [];
        $load = function (MenuEvent $e): void {
            $this->log[] = "load $e->itemId";
        };
        $delete = function (MenuEvent $e): void {
            $this->log[] = "delete $e->itemId";
        };
        $this->menu = new Menu('slots', [
            MenuItem::action('one', 'Slot 1', $load)->withSecondary('Delete', $delete),
            MenuItem::action('two', 'Slot 2', $load),
            MenuItem::action('three', 'Slot 3', $load, enabled: false)->withSecondary('Delete', $delete),
        ]);
        $this->stack->push($this->menu);
    }

    /** @return list<MenuEvent> */
    private function frame(MenuInput $menuInput, ?MenuLayout $layout = null): array
    {
        $events = $menuInput->process($this->stack, $layout);
        $this->input->endFrame();
        $this->input->releaseMouse()->release(self::DELETE);
        $this->input->endFrame();
        $menuInput->process($this->stack, $layout);

        return $events;
    }

    private function openedInput(?\Closure $pad = null): MenuInput
    {
        $menuInput = new MenuInput($this->input, $pad);
        $menuInput->process($this->stack);

        return $menuInput;
    }

    public function testDeleteKeyRunsTheSecondaryActionOfTheSelectedRow(): void
    {
        $menuInput = $this->openedInput();
        $this->input->press(self::DELETE);
        $events = $this->frame($menuInput);

        self::assertSame(['delete one'], $this->log);
        self::assertSame(MenuEventKind::Secondary, $events[0]->kind);
        self::assertSame('one', $events[0]->itemId);
    }

    public function testRowsWithoutOrDisabledHaveNoSecondaryAction(): void
    {
        $this->menu->select('two');
        self::assertNull($this->menu->secondary());
        self::assertFalse($this->menu->select('three'));
        $layout = MenuLayout::compute(new RecordingRenderer2D(1280, 720), $this->menu, new MenuStyle());
        self::assertSame([0], array_keys($layout->secondary));
    }

    public function testPadCommandRunsIt(): void
    {
        /** @var array<string, bool> $held */
        $held = [];
        $menuInput = $this->openedInput(function (MenuCommand $c) use (&$held): bool {
            return $held[$c->value] ?? false;
        });
        $held[MenuCommand::Secondary->value] = true;
        $menuInput->process($this->stack);
        $menuInput->process($this->stack);
        self::assertSame(['delete one'], $this->log, 'once per press');
    }

    public function testClickOnTheButtonDeletesAndClickBesideItActivates(): void
    {
        $style = new MenuStyle(itemHeight: 10.0);
        $layout = MenuLayout::compute(new RecordingRenderer2D(1280, 720), $this->menu, $style);
        $button = $layout->secondary[0];
        self::assertGreaterThanOrEqual(44.0, $button->width);
        self::assertGreaterThanOrEqual(44.0, $button->height);
        self::assertSame($layout->rows[0]->right(), $button->right());

        $menuInput = $this->openedInput();
        $this->menu->select('two');
        $center = $button->center();
        $this->input->setMouse($center->x, $center->y)->clickMouse();
        $events = $this->frame($menuInput, $layout);
        self::assertSame(['delete one'], $this->log, 'only the secondary action, on that row');
        self::assertSame(MenuEventKind::Secondary, $events[0]->kind);

        $this->input->setMouse($layout->rows[0]->x + 5.0, $center->y)->clickMouse();
        $this->frame($menuInput, $layout);
        self::assertSame(['delete one', 'load one'], $this->log);
    }

    public function testSecondaryCanOpenAConfirmDialog(): void
    {
        $this->menu->item('one')?->withSecondary('Delete', function (): void {
            \PHPolygon\UI\Menu\ConfirmDialog::push($this->stack, 'Delete?', '', 'Delete', 'Keep');
        });
        $this->stack->handle(MenuCommand::Secondary);
        self::assertSame('confirm', $this->stack->top()?->id);
    }

    public function testButtonIsDrawnWithItsLabel(): void
    {
        $renderer = new RecordingRenderer2D(1280, 720);
        $layout = MenuRenderer::draw($renderer, $this->menu, new MenuStyle());
        $button = $layout->secondary[0];
        $fills = array_filter($renderer->fills, static fn(array $f): bool => $f['x'] === $button->x + 4.0 && $f['y'] === $button->y + 4.0);
        self::assertCount(1, $fills);
    }
}
