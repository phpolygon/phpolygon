<?php

declare(strict_types=1);

namespace PHPolygon\UI\Menu;

/** What a menu sound hook is told about ({@see MenuStack::onSound()}); the game decides which sound each one plays. */
enum MenuSoundEvent: string
{
    /** The selection or the focused control moved, or a toggle / choice changed its value. */
    case Move = 'move';
    /** A row, a bar action or a secondary action was activated. */
    case Confirm = 'confirm';
    /** A screen was left with Back (a root screen with a back callback ran it). */
    case Back = 'back';
    /** An activation that cannot work: confirm with nothing enabled, a click on a disabled row. */
    case Denied = 'denied';
}
