<?php

declare(strict_types=1);

namespace PHPolygon\Staging;

/** What a staged key is showing to a {@see StagedDriver}. */
enum StagedPhase
{
    /** Not reached (or waiting for its demonstration): the authored rest state. */
    case Rest;
    /** The demonstration is running; the time handed along counts from its start. */
    case Demonstrating;
    /** A quiet repeat is running (movers only); the time counts from its start. */
    case Repeating;
    /** The end state. */
    case Settled;
}
