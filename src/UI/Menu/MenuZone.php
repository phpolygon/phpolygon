<?php

declare(strict_types=1);

namespace PHPolygon\UI\Menu;

/**
 * The three focus zones of a menu screen, in their order top to bottom: header actions, the rows, footer actions.
 * Tab / pad shoulder buttons move between the zones that have something focusable ({@see Menu::cycleZone()}).
 */
enum MenuZone: string
{
    case Header = 'header';
    case Rows = 'rows';
    case Footer = 'footer';
}
