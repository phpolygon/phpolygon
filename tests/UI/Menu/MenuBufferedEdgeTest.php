<?php

declare(strict_types=1);

namespace PHPolygon\Tests\UI\Menu;

use PHPolygon\Testing\ScriptedInput;
use PHPolygon\UI\Menu\Menu;
use PHPolygon\UI\Menu\MenuInput;
use PHPolygon\UI\Menu\MenuItem;
use PHPolygon\UI\Menu\MenuStack;
use PHPUnit\Framework\TestCase;

/**
 * The same latching against an input that behaves like VioInput: key edges and
 * auto-repeats stay buffered across frames until somebody reads them.
 */
final class MenuBufferedEdgeTest extends TestCase
{
    private const S = 83;
    private const ENTER = 257;

    private ScriptedInput $input;
    private MenuStack $stack;
    private int $activations = 0;

    protected function setUp(): void
    {
        $this->input = new class extends ScriptedInput {
            public function isKeyPressed(int $key): bool
            {
                $hit = isset($this->pressed[$key]);
                unset($this->pressed[$key]);

                return $hit;
            }

            public function isKeyTyped(int $key): bool
            {
                $hit = isset($this->typed[$key]) || isset($this->pressed[$key]);
                unset($this->typed[$key], $this->pressed[$key]);

                return $hit;
            }

            public function endFrame(): void
            {
                $this->buttonsPressed = [];
                $this->buttonsReleased = [];
            }
        };
        $this->stack = new MenuStack();
        $this->activations = 0;
    }

    private function menu(): Menu
    {
        $count = function (): void {
            $this->activations++;
        };

        return new Menu('m', [MenuItem::action('a', 'A', $count), MenuItem::action('b', 'B', $count)]);
    }

    private function frame(MenuInput $menuInput): void
    {
        $menuInput->process($this->stack);
        $this->input->endFrame();
    }

    public function testAStaleRepeatOfAHeldKeyDoesNotFireAfterRelease(): void
    {
        $this->input->hold(self::S);
        $this->stack->push($this->menu());
        $menuInput = new MenuInput($this->input);
        $this->frame($menuInput);
        $this->input->repeat(self::S);
        $this->frame($menuInput);

        // The last repeat and the release arrive in the same frame.
        $this->input->repeat(self::S)->release(self::S);
        $this->frame($menuInput);
        $this->frame($menuInput);
        $this->frame($menuInput);

        self::assertSame('a', $this->stack->top()?->selectedItem()?->id);
        $this->input->press(self::S);
        $this->frame($menuInput);
        self::assertSame('b', $this->stack->top()?->selectedItem()?->id);
    }

    public function testTheEnterThatOpenedTheMenuUnlatchesAfterItsRelease(): void
    {
        $this->input->press(self::ENTER);
        $this->stack->push($this->menu());
        $menuInput = new MenuInput($this->input);
        $this->frame($menuInput);
        $this->frame($menuInput);
        $this->input->release(self::ENTER);
        $this->frame($menuInput);
        $this->frame($menuInput);
        self::assertSame(0, $this->activations);

        $this->input->press(self::ENTER);
        $this->frame($menuInput);
        self::assertSame(1, $this->activations);
    }
}
