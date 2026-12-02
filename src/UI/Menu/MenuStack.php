<?php

declare(strict_types=1);

namespace PHPolygon\UI\Menu;

/**
 * The open menu screens, topmost last. Only the top screen receives commands;
 * Back on a screen above the root closes it, Back on the root only runs the
 * root's own back callback (a main menu ignores it, a pause menu resumes).
 */
final class MenuStack
{
    /** @var list<Menu> */
    private array $screens = [];

    private int $revision = 0;

    public function push(Menu $menu): void
    {
        $this->screens[] = $menu;
        $this->revision++;
    }

    public function pop(): ?Menu
    {
        $this->revision++;

        return array_pop($this->screens);
    }

    /** Changes with every push, pop, replace and clear: tells "a screen was opened" even for a reused menu. */
    public function revision(): int
    {
        return $this->revision;
    }

    /** Swap the top screen (root when empty) for $menu. */
    public function replace(Menu $menu): void
    {
        $this->revision++;
        if ($this->screens === []) {
            $this->screens[] = $menu;

            return;
        }
        array_pop($this->screens);
        $this->screens[] = $menu;
    }

    public function clear(): void
    {
        $this->revision++;
        $this->screens = [];
    }

    public function top(): ?Menu
    {
        return $this->screens === [] ? null : $this->screens[count($this->screens) - 1];
    }

    public function count(): int
    {
        return count($this->screens);
    }

    public function isEmpty(): bool
    {
        return $this->screens === [];
    }

    /** Escape: runs the top screen's back callback, then pops it unless it is the root. */
    public function back(): ?MenuEvent
    {
        $top = $this->top();
        if ($top === null) {
            return null;
        }
        $depth = count($this->screens);
        $event = $top->back();
        // The callback may have changed the stack itself (popped, pushed); only pop what is still on top.
        if ($depth > 1 && count($this->screens) === $depth && $this->top() === $top) {
            $this->pop();
        }

        return $event;
    }

    /** Route one command to the top screen. */
    public function handle(MenuCommand $command): ?MenuEvent
    {
        $top = $this->top();
        if ($top === null) {
            return null;
        }

        return match ($command) {
            MenuCommand::Up => $this->move($top, -1),
            MenuCommand::Down => $this->move($top, 1),
            MenuCommand::Left => $top->adjust(-1),
            MenuCommand::Right => $top->adjust(1),
            MenuCommand::Confirm => $top->activate(),
            MenuCommand::Back => $this->back(),
            MenuCommand::Secondary => $top->secondary(),
        };
    }

    private function move(Menu $menu, int $direction): null
    {
        $menu->moveSelection($direction);

        return null;
    }
}
