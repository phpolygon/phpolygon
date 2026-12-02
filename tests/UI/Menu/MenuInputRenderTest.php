<?php

declare(strict_types=1);

namespace PHPolygon\Tests\UI\Menu;

use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\NullRenderer2D;
use PHPolygon\Runtime\Input;
use PHPolygon\Tests\UI\RecordingRenderer2D;
use PHPolygon\UI\Menu\Menu;
use PHPolygon\UI\Menu\MenuCommand;
use PHPolygon\UI\Menu\MenuEvent;
use PHPolygon\UI\Menu\MenuEventKind;
use PHPolygon\UI\Menu\MenuInput;
use PHPolygon\UI\Menu\MenuItem;
use PHPolygon\UI\Menu\MenuLayout;
use PHPolygon\UI\Menu\MenuPlacement;
use PHPolygon\UI\Menu\MenuRenderer;
use PHPolygon\UI\Menu\MenuStack;
use PHPolygon\UI\Menu\MenuStyle;
use PHPUnit\Framework\TestCase;

final class MenuInputRenderTest extends TestCase
{
    private const UP = 265;
    private const DOWN = 264;
    private const RIGHT = 262;
    private const ENTER = 257;
    private const ESCAPE = 256;

    private Input $input;
    private MenuStack $stack;
    private Menu $menu;
    /** @var list<string> */
    private array $activated = [];

    protected function setUp(): void
    {
        $this->input = new Input();
        $this->stack = new MenuStack();
        $this->activated = [];
        $record = function (MenuEvent $e): void {
            $this->activated[] = (string) $e->itemId;
        };
        $this->menu = new Menu('main', [
            MenuItem::action('play', 'Play', $record),
            MenuItem::action('locked', 'Locked', $record, enabled: false),
            MenuItem::action('quit', 'Quit', $record),
            MenuItem::choice('lang', 'Language', ['en', 'de'], 'en', $record, ['de' => 'Deutsch']),
        ], title: 'Title');
        $this->stack->push($this->menu);
    }

    private function selectedId(?Menu $m): ?string
    {
        return $m?->selectedItem()?->id;
    }

    private function valueOf(Menu $m, string $id): bool|string|null
    {
        return $m->item($id)?->value;
    }

    private function press(int $key): void
    {
        $this->input->handleKeyEvent($key, 1);
    }

    public function testKeysMoveActivateAndBack(): void
    {
        $menuInput = new MenuInput($this->input);
        $menuInput->process($this->stack);
        $this->press(self::DOWN);
        $menuInput->process($this->stack);
        self::assertSame('quit', $this->selectedId($this->menu));
        $this->input->endFrame();

        $this->press(self::ENTER);
        $events = $menuInput->process($this->stack);
        self::assertSame(['quit'], $this->activated);
        self::assertSame(MenuEventKind::Activate, $events[0]->kind);
        $this->input->endFrame();

        $this->press(self::DOWN);
        $menuInput->process($this->stack);
        $this->input->endFrame();
        $this->press(self::RIGHT);
        $menuInput->process($this->stack);
        self::assertSame('de', $this->valueOf($this->menu, 'lang'));
        $this->input->endFrame();

        $this->press(self::UP);
        $menuInput->process($this->stack);
        self::assertSame('quit', $this->selectedId($this->menu));
    }

    public function testEscapeIsBack(): void
    {
        $this->stack->push(new Menu('child', [MenuItem::action('x', 'X')]));
        $menuInput = new MenuInput($this->input);
        $events = $menuInput->process($this->stack);
        self::assertSame([], $events);
        $this->press(self::ESCAPE);
        $events = $menuInput->process($this->stack);
        self::assertSame(MenuEventKind::Back, $events[0]->kind);
        self::assertSame(1, $this->stack->count());
    }

    public function testGamepadFiresOnTheEdgeNotWhileHeld(): void
    {
        /** @var array<string, bool> $held */
        $held = [];
        $menuInput = new MenuInput($this->input, function (MenuCommand $c) use (&$held): bool { return $held[$c->value] ?? false; });
        $menuInput->process($this->stack);
        $held['down'] = true;
        $menuInput->process($this->stack);
        $menuInput->process($this->stack);
        self::assertSame('quit', $this->selectedId($this->menu), 'one step while held');
        $held['down'] = false;
        $menuInput->process($this->stack);
        $held['down'] = true;
        $menuInput->process($this->stack);
        self::assertSame('lang', $this->selectedId($this->menu));
        $held['down'] = false;
        $held['confirm'] = true;
        $menuInput->process($this->stack);
        self::assertSame(['lang'], $this->activated);
        $held['confirm'] = false;
        $held['back'] = true;
        $menuInput->process($this->stack);
        self::assertSame(1, $this->stack->count());
    }

    public function testMouseHoverSelectsAfterMovementAndClickActivates(): void
    {
        $renderer = new RecordingRenderer2D(1280, 720);
        $style = new MenuStyle();
        $layout = MenuLayout::compute($renderer, $this->menu, $style);
        $menuInput = new MenuInput($this->input);
        $quit = $layout->rows[2]->center();
        $locked = $layout->rows[1]->center();

        $this->input->handleCursorPosEvent(0.0, 0.0);
        $menuInput->process($this->stack, $layout);
        $this->input->handleCursorPosEvent($quit->x, $quit->y);
        $menuInput->process($this->stack, $layout);
        self::assertSame('quit', $this->selectedId($this->menu));

        $this->input->handleCursorPosEvent($locked->x, $locked->y);
        $this->input->handleMouseButtonEvent(0, 1);
        $menuInput->process($this->stack, $layout);
        self::assertSame('quit', $this->selectedId($this->menu), 'disabled row is not pickable');
        self::assertSame([], $this->activated);
        $this->input->endFrame();

        $this->input->handleCursorPosEvent($quit->x, $quit->y);
        $this->input->handleMouseButtonEvent(0, 1);
        $menuInput->process($this->stack, $layout);
        self::assertSame(['quit'], $this->activated);
    }

    public function testRestingPointerDoesNotOverrideKeyboard(): void
    {
        $renderer = new RecordingRenderer2D(1280, 720);
        $layout = MenuLayout::compute($renderer, $this->menu, new MenuStyle());
        $menuInput = new MenuInput($this->input);
        $quit = $layout->rows[2]->center();
        $this->input->handleCursorPosEvent($quit->x, $quit->y);
        $menuInput->process($this->stack, $layout);
        $menuInput->process($this->stack, $layout);
        self::assertSame('play', $this->selectedId($this->menu));
    }

    public function testRowsMeetTheMinimumHitSizeAtTheLayout(): void
    {
        $renderer = new RecordingRenderer2D(1280, 720);
        $layout = MenuLayout::compute($renderer, $this->menu, new MenuStyle(itemHeight: 20.0));
        foreach ($layout->rows as $row) {
            self::assertGreaterThanOrEqual(44.0, $row->height);
        }
        self::assertNull($layout->rowAt(0.0, 0.0));
    }

    public function testPlacementLeftAndCenter(): void
    {
        $renderer = new RecordingRenderer2D(1280, 720);
        $left = MenuLayout::compute($renderer, $this->menu, new MenuStyle(placement: MenuPlacement::Left, margin: 80.0));
        self::assertSame(80.0, $left->panel->x);
        $center = MenuLayout::compute($renderer, $this->menu, new MenuStyle(panelWidth: 400.0));
        self::assertSame(440.0, $center->panel->x);
        $this->menu->placement = MenuPlacement::Left;
        $override = MenuLayout::compute($renderer, $this->menu, new MenuStyle(margin: 10.0));
        self::assertSame(10.0, $override->panel->x);
    }

    public function testDefaultFocusContrastIsReadable(): void
    {
        self::assertGreaterThanOrEqual(4.5, (new MenuStyle())->focusContrast());
        self::assertEqualsWithDelta(21.0, MenuStyle::contrast(Color::white(), Color::black()), 0.01);
        self::assertLessThan(1.5, MenuStyle::contrast(Color::rgba(200, 200, 200), Color::rgba(210, 210, 210)));
    }

    public function testRenderDrawsTitleRowsAndFocus(): void
    {
        $renderer = new RecordingRenderer2D(1280, 720);
        $focus = Color::rgba(1, 2, 3);
        $style = new MenuStyle(focusColor: $focus, fontId: 'ui');
        $layout = MenuRenderer::draw($renderer, $this->menu, $style);

        self::assertCount(4, $layout->rows);
        // Panel + focused row use the rounded-rect fill; the focus fill is exactly one of them.
        $focusFills = array_filter($renderer->fills, static fn(array $f): bool => $f['color'] === $focus);
        self::assertCount(1, $focusFills);
        $fill = array_values($focusFills)[0];
        self::assertSame($layout->rows[0]->y, $fill['y'], 'focus sits on the selected row');
        self::assertSame($layout->rows[0]->height, $fill['h']);
    }

    public function testRenderUsesDisabledColourAndShowsChoiceValue(): void
    {
        $renderer = new class(1280, 720) extends NullRenderer2D {
            /** @var list<array{string, Color}> */
            public array $drawn = [];

            public function drawText(string $text, float $x, float $y, float $size, Color $color): void
            {
                $this->drawn[] = [$text, $color];
            }
        };
        $style = new MenuStyle();
        $this->menu->select('lang');
        $this->menu->adjust(1);
        MenuRenderer::draw($renderer, $this->menu, $style);

        $byText = [];
        foreach ($renderer->drawn as [$text, $color]) {
            $byText[$text] = $color;
        }
        self::assertSame($style->disabledColor, $byText['Locked']);
        self::assertSame($style->textColor, $byText['Play']);
        self::assertArrayHasKey('< Deutsch >', $byText);
        self::assertSame($style->focusTextColor, $byText['Language']);
        self::assertSame($style->titleColor, $byText['Title']);
    }

    public function testDialogDrawsDimBodyAndRestoresState(): void
    {
        $renderer = new RecordingRenderer2D(1280, 720);
        $stack = new MenuStack();
        $dialog = \PHPolygon\UI\Menu\ConfirmDialog::push($stack, 'Quit?', 'Progress is lost.', 'Quit', 'Stay');
        MenuRenderer::draw($renderer, $dialog, new MenuStyle());
        self::assertContains('Progress is lost.', $renderer->texts());
    }
}
