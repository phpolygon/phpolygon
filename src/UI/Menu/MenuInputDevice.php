<?php

declare(strict_types=1);

namespace PHPolygon\UI\Menu;

/** Which kind of device the player used last ({@see MenuInput::device()}); picks the footer legend that is shown. */
enum MenuInputDevice: string
{
    case Keyboard = 'keyboard';
    case Pad = 'pad';
}
