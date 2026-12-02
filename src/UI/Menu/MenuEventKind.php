<?php

declare(strict_types=1);

namespace PHPolygon\UI\Menu;

/** What a menu did in answer to one command. */
enum MenuEventKind: string
{
    /** An action item was activated. */
    case Activate = 'activate';
    /** A toggle flipped or a choice cycled; {@see MenuEvent::$value} holds the new value. */
    case Change = 'change';
    /** Back / Escape / pad B. */
    case Back = 'back';
    /** A row's secondary action (delete a save slot, ...). */
    case Secondary = 'secondary';
}
