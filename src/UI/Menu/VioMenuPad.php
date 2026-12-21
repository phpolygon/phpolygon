<?php

declare(strict_types=1);

namespace PHPolygon\UI\Menu;

/** Gamepad reader for {@see MenuInput} over php-vio's process-wide pad functions. */
final class VioMenuPad
{
    private function __construct() {}

    /**
     * Held-state reader: d-pad = up/down/left/right, A = confirm, B = back, X = secondary,
     * right / left shoulder = next / previous zone (header, rows, footer), any connected pad.
     * Null when php-vio lacks the pad functions, in which case the menu simply has no pad input.
     *
     * @return (\Closure(MenuCommand): bool)|null
     */
    public static function reader(): ?\Closure
    {
        if (!function_exists('vio_gamepads') || !function_exists('vio_gamepad_buttons')) {
            return null;
        }
        $constants = [
            MenuCommand::Up->value => 'VIO_GAMEPAD_DPAD_UP',
            MenuCommand::Down->value => 'VIO_GAMEPAD_DPAD_DOWN',
            MenuCommand::Left->value => 'VIO_GAMEPAD_DPAD_LEFT',
            MenuCommand::Right->value => 'VIO_GAMEPAD_DPAD_RIGHT',
            MenuCommand::Confirm->value => 'VIO_GAMEPAD_A',
            MenuCommand::Back->value => 'VIO_GAMEPAD_B',
            MenuCommand::Secondary->value => 'VIO_GAMEPAD_X',
            MenuCommand::NextZone->value => 'VIO_GAMEPAD_RIGHT_BUMPER',
            MenuCommand::PrevZone->value => 'VIO_GAMEPAD_LEFT_BUMPER',
        ];

        return static function (MenuCommand $command) use ($constants): bool {
            $name = $constants[$command->value];
            if (!defined($name)) {
                return false;
            }
            $button = constant($name);
            foreach (vio_gamepads() as $id) {
                // Compare keys instead of indexing with a constant whose type depends on whether php-vio is loaded.
                foreach (vio_gamepad_buttons((int) $id) as $key => $pressed) {
                    if ($key === $button && $pressed === true) {
                        return true;
                    }
                }
            }

            return false;
        };
    }
}
