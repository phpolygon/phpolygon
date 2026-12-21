<?php

declare(strict_types=1);

namespace PHPolygon\Tests\UI\Menu;

use PHPolygon\Testing\ScriptedInput;
use PHPolygon\UI\Menu\Menu;
use PHPolygon\UI\Menu\MenuCommand;
use PHPolygon\UI\Menu\MenuEvent;
use PHPolygon\UI\Menu\MenuEventKind;
use PHPolygon\UI\Menu\MenuFooter;
use PHPolygon\UI\Menu\MenuInput;
use PHPolygon\UI\Menu\MenuInputDevice;
use PHPolygon\UI\Menu\MenuItem;
use PHPolygon\UI\Menu\MenuLayout;
use PHPolygon\UI\Menu\MenuRenderer;
use PHPolygon\UI\Menu\MenuStack;
use PHPolygon\UI\Menu\MenuStyle;
use PHPolygon\UI\Menu\MenuZone;
use PHPUnit\Framework\TestCase;

/** Header and footer actions: focus order, keyboard, pad shoulder buttons, pointer, rendering. */
final class MenuBarsInputTest extends TestCase
{
    private const TAB = 258;
    private const SHIFT = 340;
    private const LEFT = 263;
    private const RIGHT = 262;
    private const UP = 265;
    private const DOWN = 264;
    private const ENTER = 257;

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
        $record = function (MenuEvent $e): void {
            $this->log[] = $e->kind->value . ' ' . $e->itemId . ($e->value !== null ? ' ' . var_export($e->value, true) : '');
        };
        $this->menu = new Menu('main', [
            MenuItem::action('play', 'Play', $record),
            MenuItem::action('quit', 'Quit', $record),
        ]);
        $this->menu->setHeaderItems([
            MenuItem::choice('lang', 'Language', ['de', 'en'], 'de', $record, ['de' => 'DE', 'en' => 'EN']),
            MenuItem::action('help', 'Help', $record),
        ]);
        $this->menu->setFooterItems([
            MenuItem::action('credits', 'Credits', $record),
            MenuItem::action('off', 'Off', $record, enabled: false),
        ]);
        $this->menu->footer = new MenuFooter([], 'v1');
        $this->stack->push($this->menu);
    }

    private function open(?\Closure $pad = null): MenuInput
    {
        $menuInput = new MenuInput($this->input, $pad);
        $menuInput->process($this->stack);

        return $menuInput;
    }

    /** @param list<int> $keys pressed together this frame */
    private function frame(MenuInput $menuInput, array $keys = [], ?MenuLayout $layout = null): void
    {
        foreach ($keys as $key) {
            $this->input->press($key);
        }
        $menuInput->process($this->stack, $layout);
        $this->input->endFrame();
        foreach ($keys as $key) {
            $this->input->release($key);
        }
        $this->input->endFrame();
        $menuInput->process($this->stack, $layout);
    }

    private function focus(): string
    {
        return $this->menu->zone()->value . ':' . ($this->menu->focusedItem()?->id ?? '-');
    }

    public function testFocusOrderIsHeaderRowsFooter(): void
    {
        self::assertSame('rows:play', $this->focus());
        self::assertTrue($this->menu->cycleZone(1));
        self::assertSame('footer:credits', $this->focus());
        self::assertTrue($this->menu->cycleZone(1));
        self::assertSame('header:lang', $this->focus());
        self::assertTrue($this->menu->cycleZone(1));
        self::assertSame('rows:play', $this->focus());
        self::assertTrue($this->menu->cycleZone(-1));
        self::assertSame('header:lang', $this->focus());
    }

    public function testTabAndShiftTabCycleTheZones(): void
    {
        $menuInput = $this->open();
        $this->frame($menuInput, [self::TAB]);
        self::assertSame('footer:credits', $this->focus());
        $this->frame($menuInput, [self::SHIFT, self::TAB]);
        self::assertSame('rows:play', $this->focus());
        $this->frame($menuInput, [self::SHIFT, self::TAB]);
        self::assertSame('header:lang', $this->focus());
    }

    public function testLeftRightMoveInsideAStripAndSkipDisabledActions(): void
    {
        $menuInput = $this->open();
        $this->menu->focusBar(MenuZone::Header, 0);
        $this->frame($menuInput, [self::RIGHT]);
        self::assertSame('header:help', $this->focus());
        $this->frame($menuInput, [self::RIGHT]);
        self::assertSame('header:lang', $this->focus(), 'wraps');
        // The only other footer action is disabled: focus stays on the enabled one.
        $this->menu->focusBar(MenuZone::Footer, 0);
        $this->frame($menuInput, [self::RIGHT]);
        self::assertSame('footer:credits', $this->focus());
        self::assertFalse($this->menu->focusBar(MenuZone::Footer, 1));
    }

    public function testUpAndDownLeaveTheStripsForTheRows(): void
    {
        $menuInput = $this->open();
        $this->menu->focusBar(MenuZone::Header, 0);
        $this->frame($menuInput, [self::UP]);
        self::assertSame('header:lang', $this->focus(), 'nothing above the header');
        $this->frame($menuInput, [self::DOWN]);
        self::assertSame('rows:play', $this->focus());
        $this->menu->focusBar(MenuZone::Footer, 0);
        $this->frame($menuInput, [self::DOWN]);
        self::assertSame('footer:credits', $this->focus(), 'nothing below the footer');
        $this->frame($menuInput, [self::UP]);
        self::assertSame('rows:play', $this->focus());
    }

    public function testEnterActivatesTheFocusedActionAndAChoiceCycles(): void
    {
        $menuInput = $this->open();
        $this->menu->focusBar(MenuZone::Header, 0);
        $this->frame($menuInput, [self::ENTER]);
        self::assertSame(["change lang 'en'"], $this->log);
        self::assertSame('en', $this->menu->item('lang')?->value);
        $this->menu->focusBar(MenuZone::Footer, 0);
        $this->frame($menuInput, [self::ENTER]);
        self::assertSame(["change lang 'en'", 'activate credits'], $this->log);
    }

    public function testRowsAreNotFocusedWhileAStripHasFocus(): void
    {
        $this->menu->focusBar(MenuZone::Header, 1);
        $renderer = new LoggingRenderer2D(1280, 720);
        $style = new MenuStyle();
        MenuRenderer::draw($renderer, $this->menu, $style);
        // Exactly one focus ring accent outline (2 px): the header action, not the first row.
        $rings = array_filter($renderer->of('roundedOutline'), static fn(string $l): bool => str_ends_with($l, ' 2'));
        self::assertCount(1, $rings);
        self::assertSame(0, count(array_filter($renderer->of('rect'), static fn(string $l): bool => str_contains($l, ' 4 '))), 'no row marker bar');

        $this->menu->focusRows();
        $again = new LoggingRenderer2D(1280, 720);
        MenuRenderer::draw($again, $this->menu, $style);
        self::assertCount(1, array_filter($again->of('roundedOutline'), static fn(string $l): bool => str_ends_with($l, ' 2')));
    }

    public function testPointerFocusesAndClicksStripActions(): void
    {
        $menuInput = $this->open();
        $layout = MenuLayout::compute(new LoggingRenderer2D(1280, 720), $this->menu, new MenuStyle());
        self::assertNotNull($layout->bars);
        $help = $layout->bars->header[1];
        $this->input->setMouse($help->x + 2.0, $help->y + 2.0);
        $menuInput->process($this->stack, $layout);
        self::assertSame('header:help', $this->focus());

        $this->input->clickMouse();
        $menuInput->process($this->stack, $layout);
        self::assertSame(['activate help'], $this->log);
        $this->input->endFrame();
        $this->input->releaseMouse();
        $this->input->endFrame();
        $menuInput->process($this->stack, $layout);

        // A disabled footer action is not focusable by the pointer either.
        $off = $layout->bars->footerActions[1];
        $this->input->setMouse($off->x + 2.0, $off->y + 2.0)->clickMouse();
        $menuInput->process($this->stack, $layout);
        self::assertSame(['activate help'], $this->log);
    }

    public function testClickOnASegmentOfAChoiceSetsThatOptionAndTheCurrentOneStays(): void
    {
        $menuInput = $this->open();
        $layout = MenuLayout::compute(new LoggingRenderer2D(1280, 720), $this->menu, new MenuStyle());
        self::assertNotNull($layout->bars);
        $segments = $layout->bars->segments['header:0'];
        self::assertCount(2, $segments);
        $de = $segments[0]['rect'];
        $en = $segments[1]['rect'];

        // The current option is DE: clicking it changes nothing and fires nothing.
        $this->input->setMouse($de->x + 3.0, $de->y + 3.0);
        $menuInput->process($this->stack, $layout);
        $this->input->clickMouse();
        $menuInput->process($this->stack, $layout);
        self::assertSame('de', $this->menu->item('lang')?->value);
        self::assertSame([], $this->log);
        $this->input->endFrame();
        $this->input->releaseMouse();
        $this->input->endFrame();
        $menuInput->process($this->stack, $layout);

        // EN is set directly, not "the next one".
        $this->input->setMouse($en->x + 3.0, $en->y + 3.0)->clickMouse();
        $menuInput->process($this->stack, $layout);
        self::assertSame('en', $this->menu->item('lang')?->value);
        self::assertSame(["change lang 'en'"], $this->log);
        $this->input->endFrame();
        $this->input->releaseMouse();
        $this->input->endFrame();
        $menuInput->process($this->stack, $layout);

        // Clicking EN again keeps EN (a cycling choice would flip to DE).
        $this->input->setMouse($en->x + 4.0, $en->y + 4.0)->clickMouse();
        $menuInput->process($this->stack, $layout);
        self::assertSame('en', $this->menu->item('lang')?->value);
        self::assertSame(["change lang 'en'"], $this->log);
    }

    public function testItemLookupAndSetEnabledReachTheStrips(): void
    {
        self::assertSame('credits', $this->menu->item('credits')?->id);
        self::assertSame('lang', $this->menu->item('lang')?->id);
        $this->menu->focusBar(MenuZone::Footer, 0);
        $this->menu->setEnabled('credits', false);
        self::assertSame(MenuZone::Rows, $this->menu->zone(), 'a focused action that is switched off releases the focus');
        self::assertFalse($this->menu->item('credits')?->enabled);
    }

    public function testOnlyScreensWithStripsPollTheZoneCommandsOnThePad(): void
    {
        /** @var list<string> $asked */
        $asked = [];
        $pad = static function (MenuCommand $c) use (&$asked): bool {
            $asked[] = $c->value;

            return false;
        };
        $plain = new Menu('plain', [MenuItem::action('a', 'A')]);
        $stack = new MenuStack();
        $stack->push($plain);
        $menuInput = new MenuInput($this->input, $pad);
        $menuInput->process($stack);
        $menuInput->process($stack);
        self::assertNotContains('next_zone', $asked);
        self::assertNotContains('prev_zone', $asked);

        $asked = [];
        $stack->push($this->menu);
        $menuInput->process($stack);
        $menuInput->process($stack);
        self::assertContains('next_zone', $asked);
        self::assertContains('prev_zone', $asked);
    }

    public function testPadShoulderButtonsMoveTheZoneAndSwitchTheDevice(): void
    {
        /** @var array<string, bool> $held */
        $held = [];
        $menuInput = $this->open(static function (MenuCommand $c) use (&$held): bool {
            return $held[$c->value] ?? false;
        });
        self::assertSame(MenuInputDevice::Keyboard, $menuInput->device());
        $held[MenuCommand::NextZone->value] = true;
        $menuInput->process($this->stack);
        self::assertSame('footer:credits', $this->focus());
        self::assertSame(MenuInputDevice::Pad, $menuInput->device());
        $menuInput->process($this->stack);
        self::assertSame('footer:credits', $this->focus(), 'fires once per press');
        $held[MenuCommand::NextZone->value] = false;
        $menuInput->process($this->stack);

        $this->input->press(self::DOWN);
        $menuInput->process($this->stack);
        self::assertSame(MenuInputDevice::Keyboard, $menuInput->device());
    }

    public function testStripsOfAMenuWithoutZonesChangeNothingForTheRows(): void
    {
        $plain = new Menu('plain', [MenuItem::action('a', 'A'), MenuItem::action('b', 'B')]);
        self::assertFalse($plain->cycleZone(1));
        self::assertFalse($plain->moveBar(1));
        self::assertSame(MenuZone::Rows, $plain->zone());
        self::assertSame(MenuEventKind::Activate, $plain->activate()?->kind);
    }

    public function testASelectDuringStripFocusReturnsFocusToTheRows(): void
    {
        $this->menu->focusBar(MenuZone::Footer, 0);
        $this->menu->select('quit');
        self::assertSame('rows:quit', $this->focus());
    }

    public function testStripItemsThatBecomeUnavailableReleaseTheFocus(): void
    {
        $this->menu->focusBar(MenuZone::Footer, 0);
        $this->menu->setFooterItems([]);
        self::assertSame(MenuZone::Rows, $this->menu->zone());
    }
}
