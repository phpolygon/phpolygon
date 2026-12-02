<?php

declare(strict_types=1);

namespace PHPolygon\Tests\UI\Menu;

use PHPolygon\Testing\ScriptedInput;
use PHPolygon\Tests\UI\RecordingRenderer2D;
use PHPolygon\UI\Menu\Menu;
use PHPolygon\UI\Menu\MenuCommand;
use PHPolygon\UI\Menu\MenuInput;
use PHPolygon\UI\Menu\MenuItem;
use PHPolygon\UI\Menu\MenuLayout;
use PHPolygon\UI\Menu\MenuStack;
use PHPolygon\UI\Menu\MenuStyle;
use PHPUnit\Framework\TestCase;

/** Keys, buttons and pad controls already held when a menu opens must not act on it. */
final class MenuHeldInputTest extends TestCase
{
    private const S = 83;
    private const DOWN = 264;
    private const ENTER = 257;
    private const ESCAPE = 256;

    private ScriptedInput $input;
    private MenuStack $stack;
    /** @var list<string> */
    private array $activated = [];

    protected function setUp(): void
    {
        $this->input = new ScriptedInput();
        $this->stack = new MenuStack();
        $this->activated = [];
    }

    private function menu(string $id = 'pause'): Menu
    {
        $record = function (\PHPolygon\UI\Menu\MenuEvent $e) use ($id): void {
            $this->activated[] = "$id.$e->itemId";
        };

        return new Menu($id, [
            MenuItem::action('resume', 'Resume', $record),
            MenuItem::action('options', 'Options', $record),
            MenuItem::action('quit', 'Quit', $record),
        ]);
    }

    private function selected(): ?string
    {
        return $this->stack->top()?->selectedItem()?->id;
    }

    /** @return list<\PHPolygon\UI\Menu\MenuEvent> one frame: process, then clear the one-frame edges */
    private function frame(MenuInput $menuInput, ?MenuLayout $layout = null): array
    {
        $events = $menuInput->process($this->stack, $layout);
        $this->input->endFrame();

        return $events;
    }

    public function testKeyRepeatOfAHeldKeyDoesNotMoveTheSelection(): void
    {
        $this->input->hold(self::S);
        $this->stack->push($this->menu());
        $menuInput = new MenuInput($this->input);

        $this->frame($menuInput);
        $this->input->repeat(self::S);
        $this->frame($menuInput);
        $this->input->repeat(self::S);
        $this->frame($menuInput);
        self::assertSame('resume', $this->selected());

        $this->input->release(self::S);
        $this->frame($menuInput);
        $this->input->press(self::S);
        $this->frame($menuInput);
        self::assertSame('options', $this->selected(), 'a fresh press works');
        $this->input->repeat(self::S);
        $this->frame($menuInput);
        self::assertSame('quit', $this->selected(), 'and repeats again');
    }

    public function testTheKeyThatOpenedTheMenuDoesNotCloseItAgain(): void
    {
        $resumed = 0;
        $this->stack->push(new Menu('pause', [MenuItem::action('a', 'A')], onBack: function () use (&$resumed): void {
            $resumed++;
        }));
        $menuInput = new MenuInput($this->input);
        $this->input->press(self::ESCAPE);
        $this->frame($menuInput);
        $this->frame($menuInput);
        self::assertSame(0, $resumed);
        $this->input->release(self::ESCAPE);
        $this->frame($menuInput);
        $this->input->press(self::ESCAPE);
        $this->frame($menuInput);
        self::assertSame(1, $resumed);
    }

    public function testReopeningTheSameStackLatchesAgain(): void
    {
        $menu = $this->menu();
        $this->stack->push($menu);
        $menuInput = new MenuInput($this->input);
        $this->frame($menuInput);
        $this->stack->clear();

        $this->input->hold(self::DOWN);
        $this->stack->push($menu);
        $this->input->repeat(self::DOWN);
        $this->frame($menuInput);
        self::assertSame('resume', $this->selected());
    }

    public function testResetLatchesForAHostThatOnlyHidesTheMenu(): void
    {
        $this->stack->push($this->menu());
        $menuInput = new MenuInput($this->input);
        $this->frame($menuInput);

        $menuInput->reset();
        $this->input->press(self::ENTER);
        $this->frame($menuInput);
        self::assertSame([], $this->activated);
    }

    public function testAScreenOpenedByInputGetsNoneOfTheHeldOrQueuedCommands(): void
    {
        $child = $this->menu('child');
        $this->stack->push(new Menu('root', [MenuItem::action('open', 'Open', fn() => $this->stack->push($child))]));
        $menuInput = new MenuInput($this->input);
        $this->frame($menuInput);

        $this->input->press(self::ENTER)->hold(self::S);
        $this->frame($menuInput);
        $this->input->repeat(self::S);
        $this->frame($menuInput);
        self::assertSame($child, $this->stack->top());
        self::assertSame('resume', $this->selected());
        self::assertSame([], $this->activated);
    }

    public function testHeldPadControlsAreIgnoredUntilReleased(): void
    {
        /** @var array<string, bool> $held */
        $held = ['down' => true, 'confirm' => true];
        $this->stack->push($this->menu());
        $menuInput = new MenuInput($this->input, function (MenuCommand $c) use (&$held): bool {
            return $held[$c->value] ?? false;
        });
        $this->frame($menuInput);
        $this->frame($menuInput);
        self::assertSame('resume', $this->selected());
        self::assertSame([], $this->activated);

        $held = [];
        $this->frame($menuInput);
        $held = ['confirm' => true];
        $this->frame($menuInput);
        self::assertSame(['pause.resume'], $this->activated);
    }

    public function testTheClickThatOpenedTheMenuDoesNotActivateARow(): void
    {
        $this->stack->push($this->menu());
        $layout = MenuLayout::compute(new RecordingRenderer2D(1280, 720), $this->menu(), new MenuStyle());
        $this->stack->clear();
        $menu = $this->menu();
        $this->stack->push($menu);
        $layout = MenuLayout::compute(new RecordingRenderer2D(1280, 720), $menu, new MenuStyle());
        $row = $layout->rows[2]->center();
        $menuInput = new MenuInput($this->input);

        $this->input->setMouse($row->x, $row->y)->clickMouse();
        $this->frame($menuInput, $layout);
        $this->frame($menuInput, $layout);
        self::assertSame([], $this->activated);
        self::assertSame('resume', $this->selected(), 'a resting pointer does not select on open');

        $this->input->releaseMouse();
        $this->frame($menuInput, $layout);
        $this->input->clickMouse();
        $this->frame($menuInput, $layout);
        self::assertSame(['pause.quit'], $this->activated);
    }

    public function testALayoutOfAnotherScreenIsNotUsedForPicking(): void
    {
        $other = $this->menu('other');
        $layout = MenuLayout::compute(new RecordingRenderer2D(1280, 720), $other, new MenuStyle());
        $this->stack->push($this->menu());
        $menuInput = new MenuInput($this->input);
        $this->frame($menuInput, $layout);
        $row = $layout->rows[2]->center();
        $this->input->setMouse($row->x, $row->y)->clickMouse();
        $this->frame($menuInput, $layout);
        self::assertSame([], $this->activated);
    }

    public function testASuppressedInputIsLatchedOnceItCanBeRead(): void
    {
        $this->stack->push($this->menu());
        $menuInput = new MenuInput($this->input);
        $this->input->suppress();
        $this->frame($menuInput);
        $this->input->unsuppress();
        $this->input->press(self::ENTER);
        $this->frame($menuInput);
        self::assertSame([], $this->activated);
    }
}
