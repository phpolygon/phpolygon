<?php

declare(strict_types=1);

namespace PHPolygon\Component;

/** Seconds since a {@see Conversation} began, shared by its two halves. */
final class ConversationClock
{
    public float $seconds = 0.0;

    /** Tick the clock was last advanced in, so it runs once per update whichever half is visited first. */
    public int $tick = -1;
}
