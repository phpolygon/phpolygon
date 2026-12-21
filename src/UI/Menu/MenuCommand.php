<?php

declare(strict_types=1);

namespace PHPolygon\UI\Menu;

/** Device-independent menu input, produced by {@see MenuInput} and consumed by {@see MenuStack::handle()}. */
enum MenuCommand: string
{
    case Up = 'up';
    case Down = 'down';
    case Left = 'left';
    case Right = 'right';
    case Confirm = 'confirm';
    case Back = 'back';
    /** The selected row's extra action (Delete / pad X), see {@see MenuItem::withSecondary()}. */
    case Secondary = 'secondary';
    /**
     * Tab / pad right shoulder: focus the next zone (header actions, rows, footer actions). Only polled for a
     * screen that has header or footer actions ({@see Menu::hasBars()}), so a pad reader of an older game is never
     * asked about it for the screens it knows.
     */
    case NextZone = 'next_zone';
    /** Shift+Tab / pad left shoulder: the previous zone. */
    case PrevZone = 'prev_zone';
}
