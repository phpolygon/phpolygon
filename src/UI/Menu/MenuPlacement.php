<?php

declare(strict_types=1);

namespace PHPolygon\UI\Menu;

enum MenuPlacement: string
{
    /** Panel against the left edge, vertically centred (main menus over a scene). */
    case Left = 'left';
    /** Panel in the middle of the screen (pause menu, dialogs). */
    case Center = 'center';
}
