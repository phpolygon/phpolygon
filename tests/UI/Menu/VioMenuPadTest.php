<?php

declare(strict_types=1);

namespace PHPolygon\Tests\UI\Menu;

use PHPolygon\UI\Menu\MenuCommand;
use PHPolygon\UI\Menu\VioMenuPad;
use PHPUnit\Framework\TestCase;

/** Runs the reader against php-vio's virtual gamepad; skips without it. */
final class VioMenuPadTest extends TestCase
{
    private const SLOT = 15;

    public function testReaderMapsPadButtonsToCommands(): void
    {
        if (!function_exists('vio_virtual_gamepad_connect') || !function_exists('vio_inject_gamepad_button')) {
            self::markTestSkipped('php-vio without virtual gamepads');
        }
        $reader = VioMenuPad::reader();
        self::assertNotNull($reader);
        $buttons = [
            'VIO_GAMEPAD_DPAD_UP' => MenuCommand::Up,
            'VIO_GAMEPAD_DPAD_DOWN' => MenuCommand::Down,
            'VIO_GAMEPAD_DPAD_LEFT' => MenuCommand::Left,
            'VIO_GAMEPAD_DPAD_RIGHT' => MenuCommand::Right,
            'VIO_GAMEPAD_A' => MenuCommand::Confirm,
            'VIO_GAMEPAD_B' => MenuCommand::Back,
            'VIO_GAMEPAD_X' => MenuCommand::Secondary,
        ];

        vio_virtual_gamepad_connect(self::SLOT);
        try {
            foreach ($buttons as $constant => $command) {
                $button = constant($constant);
                self::assertIsInt($button);
                vio_inject_gamepad_button(self::SLOT, $button, 1);
                self::assertTrue($reader($command), $constant);
                vio_inject_gamepad_button(self::SLOT, $button, 0);
                self::assertFalse($reader($command), $constant);
            }
        } finally {
            vio_virtual_gamepad_disconnect(self::SLOT);
        }
    }
}
