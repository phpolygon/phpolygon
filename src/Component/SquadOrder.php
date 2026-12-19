<?php

declare(strict_types=1);

namespace PHPolygon\Component;

/** What a {@see SquadMember} was told to do. */
enum SquadOrder: string
{
    /** Stay in formation behind the leader. */
    case Follow = 'follow';
    /** Go to the ordered point and stay there. */
    case Move = 'move';
    /** Stay where it stands. */
    case Hold = 'hold';
}
