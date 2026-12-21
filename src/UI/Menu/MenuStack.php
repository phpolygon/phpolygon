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

    /** @var (\Closure(MenuSoundEvent, Menu): void)|null */
    private ?\Closure $soundHook = null;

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

    /**
     * Sound hook: called with {@see MenuSoundEvent} and the screen it happened on, for what the player does through
     * {@see handle()} and through {@see MenuInput}'s pointer. The engine ships no sounds; the game plays its own.
     * Null removes the hook.
     *
     * @param (\Closure(MenuSoundEvent, Menu): void)|null $hook
     */
    public function onSound(?\Closure $hook): void
    {
        $this->soundHook = $hook;
    }

    /** Report a menu sound (no-op without a hook). Used by the input layer for pointer actions. */
    public function sound(MenuSoundEvent $event, ?Menu $menu = null): void
    {
        $menu ??= $this->top();
        if ($this->soundHook !== null && $menu !== null) {
            ($this->soundHook)($event, $menu);
        }
    }

    /** Escape: runs the top screen's back callback, then pops it unless it is the root. */
    public function back(): ?MenuEvent
    {
        $top = $this->top();
        if ($top === null) {
            return null;
        }
        $depth = count($this->screens);
        // A root without a back callback ignores Escape: nothing happened, so there is nothing to hear either.
        if ($depth > 1 || $top->onBack !== null) {
            $this->sound(MenuSoundEvent::Back, $top);
        }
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
            MenuCommand::Left => $this->sideways($top, -1),
            MenuCommand::Right => $this->sideways($top, 1),
            MenuCommand::Confirm => $this->confirm($top),
            MenuCommand::Back => $this->back(),
            MenuCommand::Secondary => $this->secondary($top),
            MenuCommand::NextZone => $this->zone($top, 1),
            MenuCommand::PrevZone => $this->zone($top, -1),
        };
    }

    /** Up / Down: between rows; out of a header / footer strip back into the rows. */
    private function move(Menu $menu, int $direction): null
    {
        $zone = $menu->zone();
        $before = $menu->selectedIndex();
        if ($zone === MenuZone::Rows) {
            $menu->moveSelection($direction);
            $moved = $menu->selectedIndex() !== $before;
        } elseif (($zone === MenuZone::Header && $direction > 0) || ($zone === MenuZone::Footer && $direction < 0)) {
            $moved = $menu->focusRows();
        } else {
            $moved = false;
        }
        if ($moved) {
            $this->sound(MenuSoundEvent::Move, $menu);
        }

        return null;
    }

    /** Left / Right: change a row's value; inside a header / footer strip move between its actions. */
    private function sideways(Menu $menu, int $direction): ?MenuEvent
    {
        if ($menu->zone() !== MenuZone::Rows) {
            if ($menu->moveBar($direction)) {
                $this->sound(MenuSoundEvent::Move, $menu);
            }

            return null;
        }
        $event = $menu->adjust($direction);
        if ($event !== null) {
            $this->sound(MenuSoundEvent::Move, $menu);
        }

        return $event;
    }

    private function confirm(Menu $menu): ?MenuEvent
    {
        $event = $menu->activate();
        $this->sound($event !== null ? MenuSoundEvent::Confirm : MenuSoundEvent::Denied, $menu);

        return $event;
    }

    private function secondary(Menu $menu): ?MenuEvent
    {
        $event = $menu->secondary();
        if ($event !== null) {
            $this->sound(MenuSoundEvent::Confirm, $menu);
        }

        return $event;
    }

    private function zone(Menu $menu, int $direction): null
    {
        if ($menu->cycleZone($direction)) {
            $this->sound(MenuSoundEvent::Move, $menu);
        }

        return null;
    }
}
