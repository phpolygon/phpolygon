<?php

declare(strict_types=1);

namespace PHPolygon\Social;

/**
 * What each figure in a conversation does at one moment, from {@see ConversationTimeline::at()}.
 *
 * `$speaker` is the index of the speaking participant. The speaker's gesture is '' (talking without moving) or
 * {@see self::GESTURE}; a listener's is '' (listening idle) or {@see self::NOD}. `$nodders` lists the listeners that nod
 * now, `$listenerGesture` is NOD when any does (a pair has one listener). `$variant` is a stable number for the current
 * gesture, for picking one of several clips; `$turn` counts the speaker turns since the start.
 */
final readonly class ConversationBeat
{
    public const string GESTURE = 'gesture';
    public const string NOD = 'nod';

    /** @param list<int> $nodders */
    public function __construct(
        public int $speaker,
        public string $speakerGesture,
        public string $listenerGesture,
        public int $variant,
        public int $turn,
        public array $nodders = [],
    ) {}

    /** The gesture of participant $participant right now. */
    public function gestureOf(int $participant): string
    {
        if ($participant === $this->speaker) {
            return $this->speakerGesture;
        }

        return in_array($participant, $this->nodders, true) ? self::NOD : '';
    }

    public function isSpeaking(int $participant): bool
    {
        return $participant === $this->speaker;
    }
}
