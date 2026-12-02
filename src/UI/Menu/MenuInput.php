<?php

declare(strict_types=1);

namespace PHPolygon\UI\Menu;

use PHPolygon\Runtime\InputInterface;

/**
 * Turns keyboard, mouse and gamepad state into {@see MenuCommand}s and feeds
 * them to a {@see MenuStack}. Reads only {@see InputInterface}, so a test drives
 * it by injecting key presses into an {@see \PHPolygon\Runtime\Input}.
 *
 * Keys: arrows or W/A/S/D move and adjust, Enter / Space confirm, Escape backs out.
 * Mouse: moving the pointer over a row selects it, a left click selects and
 * activates it. Gamepad: d-pad, A confirms, B backs; the engine's InputInterface
 * has no pad API, so pass a reader such as {@see VioMenuPad::reader()}.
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
    private const KEY_W = 87;
    private const KEY_A = 65;
    private const KEY_S = 83;
    private const KEY_D = 68;
    private const MOUSE_LEFT = 0;

    /** @var array<string, bool> pad state of the previous call, for edge detection */
    private array $padPrev = [];
    private ?float $lastX = null;
    private ?float $lastY = null;

    /**
     * @param (\Closure(MenuCommand): bool)|null $pad whether the pad control for a command is held right now
     */
    public function __construct(
        private readonly InputInterface $input,
        private readonly ?\Closure $pad = null,
    ) {}

    /**
     * Call once per frame. $layout (from the last {@see MenuRenderer::draw()}) enables mouse picking.
     *
     * @return list<MenuEvent> what the menus did this frame
     */
    public function process(MenuStack $stack, ?MenuLayout $layout = null): array
    {
        $events = [];
        foreach ($this->commands() as $command) {
            $event = $stack->handle($command);
            if ($event !== null) {
                $events[] = $event;
            }
        }
        if ($layout !== null) {
            $event = $this->pointer($stack, $layout);
            if ($event !== null) {
                $events[] = $event;
            }
        }

        return $events;
    }

    /** @return list<MenuCommand> keyboard and pad commands of this frame, in a stable order */
    public function commands(): array
    {
        $commands = [];
        $keys = [
            [MenuCommand::Up, [self::KEY_UP, self::KEY_W]],
            [MenuCommand::Down, [self::KEY_DOWN, self::KEY_S]],
            [MenuCommand::Left, [self::KEY_LEFT, self::KEY_A]],
            [MenuCommand::Right, [self::KEY_RIGHT, self::KEY_D]],
            [MenuCommand::Confirm, [self::KEY_ENTER, self::KEY_KP_ENTER, self::KEY_SPACE]],
            [MenuCommand::Back, [self::KEY_ESCAPE]],
        ];
        $padNow = [];
        foreach ($keys as [$command, $codes]) {
            $fired = false;
            foreach ($codes as $code) {
                // Navigation repeats while held; confirm and back fire once per press.
                $hit = in_array($command, [MenuCommand::Confirm, MenuCommand::Back], true)
                    ? $this->input->isKeyPressed($code)
                    : $this->input->isKeyTyped($code);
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

    private function pointer(MenuStack $stack, MenuLayout $layout): ?MenuEvent
    {
        $menu = $stack->top();
        if ($menu === null) {
            return null;
        }
        $x = $this->input->getMouseX();
        $y = $this->input->getMouseY();
        $moved = $this->lastX !== null && ($x !== $this->lastX || $y !== $this->lastY);
        $this->lastX = $x;
        $this->lastY = $y;

        $row = $layout->rowAt($x, $y);
        if ($row === null) {
            return null;
        }
        $clicked = $this->input->isMouseButtonPressed(self::MOUSE_LEFT);
        // A resting pointer must not fight the keyboard: hover only selects once it moved.
        if ($moved || $clicked) {
            $menu->selectIndex($row);
        }

        return $clicked && $menu->selectedIndex() === $row ? $menu->activate() : null;
    }
}
