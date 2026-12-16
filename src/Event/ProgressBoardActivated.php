<?php

declare(strict_types=1);

namespace PHPolygon\Event;

/**
 * The player used a {@see \PHPolygon\Component\ProgressBoard} ({@see \PHPolygon\Component\ProgressBoard::activate()}).
 * `$lines` are the board's lines as the game's resolver turned them into plain strings (empty slots left out), ready to
 * hand to the game's own dialogue.
 */
final readonly class ProgressBoardActivated
{
    /** @param list<string> $lines */
    public function __construct(
        public int $entityId,
        public float $progress,
        public array $lines,
    ) {}
}
