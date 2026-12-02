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
}
