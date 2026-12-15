<?php

declare(strict_types=1);

namespace PHPolygon\Social;

/**
 * What each of two figures in a conversation does at one moment, from {@see ConversationTimeline::at()}.
 *
 * `$speaker` is 0 or 1. The speaker's gesture is '' (talking without moving) or {@see self::GESTURE}; the listener's is ''
 * (listening idle) or {@see self::NOD}. `$variant` is a stable number for the current gesture, for picking one of several clips.
 */
final readonly class ConversationBeat
{
    public const string GESTURE = 'gesture';
    public const string NOD = 'nod';

    public function __construct(
        public int $speaker,
        public string $speakerGesture,
        public string $listenerGesture,
        public int $variant,
        public int $turn,
    ) {}

    /** The gesture of participant 0 or 1 right now. */
    public function gestureOf(int $participant): string
    {
        return $participant === $this->speaker ? $this->speakerGesture : $this->listenerGesture;
    }

    public function isSpeaking(int $participant): bool
    {
        return $participant === $this->speaker;
    }
}
