<?php

declare(strict_types=1);

namespace PHPolygon\UI\Menu;

/** What a row means; {@see MenuStyle} gives each role its colour. */
enum MenuRole: string
{
    case Default = 'default';
    /** The affirmative choice (continue, accept, save). */
    case Confirm = 'confirm';
    /** Destructive or irreversible (delete, abandon, quit without saving). */
    case Danger = 'danger';
}
