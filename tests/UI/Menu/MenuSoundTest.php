<?php

declare(strict_types=1);

namespace PHPolygon\Tests\UI\Menu;

use PHPolygon\Testing\ScriptedInput;
use PHPolygon\UI\Menu\Menu;
use PHPolygon\UI\Menu\MenuCommand;
use PHPolygon\UI\Menu\MenuInput;
use PHPolygon\UI\Menu\MenuItem;
use PHPolygon\UI\Menu\MenuLayout;
use PHPolygon\UI\Menu\MenuSoundEvent;
use PHPolygon\UI\Menu\MenuStack;
use PHPolygon\UI\Menu\MenuStyle;
use PHPUnit\Framework\TestCase;

/** The sound hook: what the game is told for keyboard, pad and pointer, and when it stays silent. */
final class MenuSoundTest extends TestCase
{
    private ScriptedInput $input;
    private MenuStack $stack;
    private Menu $menu;
    /** @var list<string> */
    private array $heard = [];

    protected function setUp(): void
    {
        $this->input = new ScriptedInput();
        $this->stack = new MenuStack();
        $this->heard = [];
        $this->menu = new Menu('main', [
            MenuItem::action('play', 'Play'),
            MenuItem::action('locked', 'Locked', enabled: false),
            MenuItem::toggle('fx', 'Effects', false),
            MenuItem::action('quit', 'Quit'),
        ]);
        $this->stack->push($this->menu);
        $this->stack->onSound(function (MenuSoundEvent $e, Menu $m): void {
            $this->heard[] = $e->value . '@' . $m->id;
        });
    }

    public function testMoveConfirmAndValueChange(): void
    {
        $this->stack->handle(MenuCommand::Down);          // play -> fx (locked skipped)
        $this->stack->handle(MenuCommand::Right);         // fx on
        $this->stack->handle(MenuCommand::Confirm);       // fx flips
        self::assertSame(['move@main', 'move@main', 'confirm@main'], $this->heard);
    }

    public function testNoMoveSoundWhenTheSelectionStays(): void
    {
        $single = new Menu('one', [MenuItem::action('only', 'Only')]);
        $stack = new MenuStack();
        $stack->push($single);
        $heard = [];
        $stack->onSound(static function (MenuSoundEvent $e) use (&$heard): void {
            $heard[] = $e->value;
        });
        $stack->handle(MenuCommand::Down);
        $stack->handle(MenuCommand::Up);
        $stack->handle(MenuCommand::Left);     // an action has nothing to adjust
        self::assertSame([], $heard);
    }

    public function testConfirmWithNothingEnabledIsDenied(): void
    {
        $locked = new Menu('locked', [MenuItem::action('a', 'A', enabled: false)]);
        $stack = new MenuStack();
        $stack->push($locked);
        $heard = [];
        $stack->onSound(static function (MenuSoundEvent $e) use (&$heard): void {
            $heard[] = $e->value;
        });
        $stack->handle(MenuCommand::Confirm);
        self::assertSame(['denied'], $heard);
    }

    public function testBackSoundsOnlyWhereBackDoesSomething(): void
    {
        $this->stack->handle(MenuCommand::Back);          // root without a callback ignores Escape
        self::assertSame([], $this->heard);

        $this->stack->push(new Menu('sub', [MenuItem::action('x', 'X')]));
        $this->stack->handle(MenuCommand::Back);
        self::assertSame(['back@sub'], $this->heard);

        $pause = new Menu('pause', [MenuItem::action('x', 'X')], onBack: static function (): void {});
        $stack = new MenuStack();
        $stack->push($pause);
        $heard = [];
        $stack->onSound(static function (MenuSoundEvent $e) use (&$heard): void {
            $heard[] = $e->value;
        });
        $stack->handle(MenuCommand::Back);
        self::assertSame(['back'], $heard);
    }

    public function testSecondaryActionConfirmsAndAPlainRowStaysSilent(): void
    {
        $menu = new Menu('slots', [MenuItem::action('a', 'A')->withSecondary('Del'), MenuItem::action('b', 'B')]);
        $stack = new MenuStack();
        $stack->push($menu);
        $heard = [];
        $stack->onSound(static function (MenuSoundEvent $e) use (&$heard): void {
            $heard[] = $e->value;
        });
        $stack->handle(MenuCommand::Secondary);
        $stack->handle(MenuCommand::Down);
        $stack->handle(MenuCommand::Secondary);
        self::assertSame(['confirm', 'move'], $heard);
    }

    public function testPointerHoverMovesClickConfirmsAndDisabledRowIsDenied(): void
    {
        $menuInput = new MenuInput($this->input);
        $layout = MenuLayout::compute(new LoggingRenderer2D(1280, 720), $this->menu, new MenuStyle());
        $menuInput->process($this->stack, $layout);

        $quit = $layout->rows[3];
        $this->input->setMouse($quit->x + 5.0, $quit->y + 5.0);
        $menuInput->process($this->stack, $layout);
        self::assertSame(['move@main'], $this->heard);
        $menuInput->process($this->stack, $layout);
        self::assertSame(['move@main'], $this->heard, 'a resting pointer is silent');

        $this->input->clickMouse();
        $menuInput->process($this->stack, $layout);
        self::assertSame(['move@main', 'confirm@main'], $this->heard);
        $this->input->endFrame();
        $this->input->releaseMouse();
        $this->input->endFrame();
        $menuInput->process($this->stack, $layout);

        $locked = $layout->rows[1];
        $this->heard = [];
        $this->input->setMouse($locked->x + 5.0, $locked->y + 5.0)->clickMouse();
        $menuInput->process($this->stack, $layout);
        self::assertSame(['denied@main'], $this->heard);
    }

    public function testNoHookIsNoProblemAndTheHookCanBeRemoved(): void
    {
        $this->stack->onSound(null);
        $this->stack->handle(MenuCommand::Down);
        self::assertSame([], $this->heard);
    }
}
