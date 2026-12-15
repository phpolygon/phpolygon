<?php

declare(strict_types=1);

namespace PHPolygon\Social;

use PHPolygon\Math\KeyedRandom;

/**
 * The deterministic course of a small conversation between two figures: who speaks when, and when the speaker
 * gestures and the listener nods. A pure function of the seed and the time since it began: the same seed gives the
 * same course whatever the frame rate, and two figures with different seeds drift apart.
 *
 * Turns last `$minTurn`..`$maxTurn` seconds and alternate (who starts comes from the seed). Within a turn the speaker
 * makes a gesture every `$gestureGap`..`2 * $gestureGap` seconds (it lasts `$gestureLength`); the listener nods
 * partway through a gesture with probability `$nodChance` (it lasts `$nodLength`). Values are the caller's: the engine
 * has no clip names, see {@see \PHPolygon\Component\Conversation}.
 */
final class ConversationTimeline
{
    /** Cached current turn: index, start, end and its gesture slots. */
    private int $turn = -1;
    private float $turnStart = 0.0;
    private float $turnEnd = 0.0;

    /** @var list<array{0: float, 1: float, 2: bool, 3: int}> start, end, listener nods, variant */
    private array $slots = [];

    public function __construct(
        public readonly int $seed,
        public readonly float $minTurn = 3.0,
        public readonly float $maxTurn = 8.0,
        public readonly float $gestureGap = 1.2,
        public readonly float $gestureLength = 1.4,
        public readonly float $nodChance = 0.6,
        public readonly float $nodLength = 0.8,
    ) {
        if ($minTurn <= 0.0 || $maxTurn < $minTurn || $gestureGap <= 0.0 || $gestureLength <= 0.0) {
            throw new \InvalidArgumentException('Conversation timings must be positive and minTurn <= maxTurn.');
        }
    }

    public function at(float $t): ConversationBeat
    {
        $t = max(0.0, $t);
        if ($this->turn < 0 || $t < $this->turnStart) {
            $this->enter(0, 0.0);
        }
        while ($t >= $this->turnEnd) {
            $this->enter($this->turn + 1, $this->turnEnd);
        }

        $speaker = (($this->turn + ($this->seed & 1)) & 1);
        $speakerGesture = '';
        $listenerGesture = '';
        $variant = 0;
        foreach ($this->slots as [$start, $end, $nods, $slotVariant]) {
            if ($t >= $start && $t < $end) {
                $speakerGesture = ConversationBeat::GESTURE;
                $variant = $slotVariant;
                if ($nods && $t >= $start + ($end - $start) * 0.35 && $t < $start + ($end - $start) * 0.35 + $this->nodLength) {
                    $listenerGesture = ConversationBeat::NOD;
                }
                break;
            }
        }

        return new ConversationBeat($speaker, $speakerGesture, $listenerGesture, $variant, $this->turn);
    }

    private function enter(int $turn, float $start): void
    {
        $this->turn = $turn;
        $this->turnStart = $start;
        $length = KeyedRandom::between("conv:{$this->seed}:turn:{$turn}", $this->minTurn, $this->maxTurn);
        $this->turnEnd = $start + $length;
        $this->slots = [];
        $at = $start + KeyedRandom::between("conv:{$this->seed}:{$turn}:lead", 0.3, $this->gestureGap);
        for ($k = 0; $at + $this->gestureLength <= $this->turnEnd; $k++) {
            $key = "conv:{$this->seed}:{$turn}:{$k}";
            $this->slots[] = [
                $at,
                $at + $this->gestureLength,
                KeyedRandom::between("{$key}:nod", 0.0, 1.0) < $this->nodChance,
                KeyedRandom::int("{$key}:variant", 1 << 20),
            ];
            $at += $this->gestureLength + KeyedRandom::between("{$key}:gap", $this->gestureGap, 2.0 * $this->gestureGap);
        }
    }
}
