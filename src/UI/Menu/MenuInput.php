<?php

declare(strict_types=1);

namespace PHPolygon\UI\Menu;

use PHPolygon\Runtime\InputInterface;

/**
 * Turns keyboard, mouse and gamepad state into {@see MenuCommand}s and feeds
 * them to a {@see MenuStack}. Reads only {@see InputInterface}, so a test drives
 * it with a {@see \PHPolygon\Testing\ScriptedInput}.
 *
 * Keys: arrows or W/A/S/D move and adjust, Enter / Space confirm, Escape backs out,
 * Delete runs the selected row's secondary action.
 * Mouse: moving the pointer over a row selects it, a left click selects and
 * activates it (on the row's second button: its secondary action instead).
 * Gamepad: d-pad, A confirms, B backs, X secondary; the engine's InputInterface
 * has no pad API, so pass a reader such as {@see VioMenuPad::reader()}.
 *
 * Whatever is already held when a screen opens (first call, any stack change,
 * {@see reset()}) is ignored until it was released: no key repeat moves the
 * selection of a menu the player has not seen, and the press or click that
 * opened a screen does not act on it.
 */
final class MenuInput
{
    private const KEY_SPACE = 32;
    private const KEY_ESCAPE = 256;
    private const KEY_ENTER = 257;
    private const KEY_RIGHT = 262;
    private const KEY_LEFT = 263;
    private const KEY_DOWN = 264;
    private const KEY_UP = 265;
    private const KEY_KP_ENTER = 335;
    private const KEY_DELETE = 261;
    private const KEY_W = 87;
    private const KEY_A = 65;
    private const KEY_S = 83;
    private const KEY_D = 68;
    private const MOUSE_LEFT = 0;

    /** @var array<string, bool> pad state of the previous call, for edge detection */
    private array $padPrev = [];
    private ?float $lastX = null;
    private ?float $lastY = null;

    /** @var array<int, true> keys ignored until they are up again */
    private array $latchedKeys = [];
    private bool $latchedMouse = false;
    private bool $latchPending = true;
    private ?MenuStack $stack = null;
    private int $revision = 0;

    /**
     * @param (\Closure(MenuCommand): bool)|null $pad whether the pad control for a command is held right now
     * @param list<int> $secondaryKeys keys for the selected row's secondary action
     */
    public function __construct(
        private readonly InputInterface $input,
        private readonly ?\Closure $pad = null,
        private readonly array $secondaryKeys = [self::KEY_DELETE],
    ) {}

    /**
     * Treat the next call as the opening of a menu. Needed only when a host hides
     * and shows a menu without touching the stack.
     */
    public function reset(): void
    {
        $this->latchPending = true;
    }

    /**
     * Call once per frame. $layout (from the last {@see MenuRenderer::draw()}) enables mouse picking.
     *
     * @return list<MenuEvent> what the menus did this frame
     */
    public function process(MenuStack $stack, ?MenuLayout $layout = null): array
    {
        $this->releaseLatches();
        if ($this->latchPending || $stack !== $this->stack || $stack->revision() !== $this->revision) {
            $this->latch($stack);
        }

        $events = [];
        foreach ($this->commands() as $command) {
            $event = $stack->handle($command);
            if ($event !== null) {
                $events[] = $event;
            }
            if ($stack->revision() !== $this->revision) {
                // Another screen is up now: the rest of this frame's input was meant for the old one.
                $this->latch($stack);

                return $events;
            }
        }
        if ($layout !== null && $layout->menu === $stack->top()) {
            $event = $this->pointer($layout);
            if ($event !== null) {
                $events[] = $event;
            }
            if ($stack->revision() !== $this->revision) {
                $this->latch($stack);
            }
        }

        return $events;
    }

    /** @return list<MenuCommand> keyboard and pad commands of this frame, in a stable order */
    public function commands(): array
    {
        $commands = [];
        $padNow = [];
        foreach (MenuCommand::cases() as $command) {
            $fired = false;
            foreach ($this->keysOf($command) as $code) {
                if (isset($this->latchedKeys[$code])) {
                    continue;
                }
                // Navigation repeats while held; confirm, back and secondary fire once per press.
                $hit = match ($command) {
                    MenuCommand::Up, MenuCommand::Down, MenuCommand::Left, MenuCommand::Right => $this->input->isKeyTyped($code),
                    MenuCommand::Confirm, MenuCommand::Back, MenuCommand::Secondary => $this->input->isKeyPressed($code),
                };
                $fired = $fired || $hit;
            }
            if ($this->pad !== null) {
                $held = ($this->pad)($command);
                $padNow[$command->value] = $held;
                $fired = $fired || ($held && !($this->padPrev[$command->value] ?? false));
            }
            if ($fired) {
                $commands[] = $command;
            }
        }
        $this->padPrev = $padNow;

        return $commands;
    }

    /** @return list<int> */
    private function keysOf(MenuCommand $command): array
    {
        return match ($command) {
            MenuCommand::Up => [self::KEY_UP, self::KEY_W],
            MenuCommand::Down => [self::KEY_DOWN, self::KEY_S],
            MenuCommand::Left => [self::KEY_LEFT, self::KEY_A],
            MenuCommand::Right => [self::KEY_RIGHT, self::KEY_D],
            MenuCommand::Confirm => [self::KEY_ENTER, self::KEY_KP_ENTER, self::KEY_SPACE],
            MenuCommand::Back => [self::KEY_ESCAPE],
            MenuCommand::Secondary => $this->secondaryKeys,
        };
    }

    /** Remember everything that is held (or was pressed this frame) as belonging to the previous screen. */
    private function latch(MenuStack $stack): void
    {
        $this->stack = $stack;
        $this->revision = $stack->revision();
        // A suppressed input reports nothing; look again once it can be read.
        $this->latchPending = $this->input->isSuppressed();

        $this->latchedKeys = [];
        $this->padPrev = [];
        foreach (MenuCommand::cases() as $command) {
            foreach ($this->keysOf($command) as $code) {
                $down = $this->input->isKeyDown($code);
                $pressed = $this->input->isKeyPressed($code);
                $typed = $this->input->isKeyTyped($code);
                if ($down || $pressed || $typed) {
                    $this->latchedKeys[$code] = true;
                }
            }
            if ($this->pad !== null) {
                $this->padPrev[$command->value] = ($this->pad)($command);
            }
        }
        $this->latchedMouse = $this->input->isMouseButtonDown(self::MOUSE_LEFT)
            || $this->input->isMouseButtonPressed(self::MOUSE_LEFT);
        // A pointer resting where the new screen appears has not "moved onto" a row.
        $this->lastX = $this->input->getMouseX();
        $this->lastY = $this->input->getMouseY();
    }

    private function releaseLatches(): void
    {
        if ($this->input->isSuppressed()) {
            return;
        }
        foreach (array_keys($this->latchedKeys) as $code) {
            // Read the edges on every call, held or not: VioInput buffers presses and
            // auto-repeats until somebody reads them, and a left-over one would fire
            // right after the release. They must also be gone before unlatching,
            // because several update ticks can share one input frame.
            $down = $this->input->isKeyDown($code);
            $pressed = $this->input->isKeyPressed($code);
            $typed = $this->input->isKeyTyped($code);
            if (!$down && !$pressed && !$typed) {
                unset($this->latchedKeys[$code]);
            }
        }
        if ($this->latchedMouse
            && !$this->input->isMouseButtonDown(self::MOUSE_LEFT)
            && !$this->input->isMouseButtonPressed(self::MOUSE_LEFT)) {
            $this->latchedMouse = false;
        }
    }

    private function pointer(MenuLayout $layout): ?MenuEvent
    {
        $menu = $layout->menu;
        $x = $this->input->getMouseX();
        $y = $this->input->getMouseY();
        $moved = $x !== $this->lastX || $y !== $this->lastY;
        $this->lastX = $x;
        $this->lastY = $y;

        $row = $layout->rowAt($x, $y);
        if ($row === null) {
            return null;
        }
        $clicked = !$this->latchedMouse && $this->input->isMouseButtonPressed(self::MOUSE_LEFT);
        // A resting pointer must not fight the keyboard: hover only selects once it moved.
        if ($moved || $clicked) {
            $menu->selectIndex($row);
        }

        if (!$clicked || $menu->selectedIndex() !== $row) {
            return null;
        }

        return $layout->secondaryAt($x, $y) === $row ? $menu->secondary() : $menu->activate();
    }
}
