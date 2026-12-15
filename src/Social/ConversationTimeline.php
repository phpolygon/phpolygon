<?php

declare(strict_types=1);

namespace PHPolygon\Social;

use PHPolygon\Math\KeyedRandom;

/**
 * The deterministic course of a small conversation: who speaks when, and when the speaker gestures and the listeners
 * nod. A pure function of the seed and the time since it began: the same seed gives the same course whatever the frame
 * rate, and two figures with different seeds drift apart.
 *
 * Turns last `$minTurn`..`$maxTurn` seconds. With two participants they alternate (who starts comes from the seed); with
 * more, the next speaker is drawn from the seed among the others. Within a turn the speaker makes a gesture every
 * `$gestureGap`..`2 * $gestureGap` seconds (it lasts `$gestureLength`); each listener nods partway through a gesture with
 * probability `$nodChance` (it lasts `$nodLength`). Values are the caller's: the engine has no clip names, see
 * {@see \PHPolygon\Component\Conversation}.
 */
final class ConversationTimeline
{
    /** Cached current turn: index, speaker, start, end and its gesture slots. */
    private int $turn = -1;
    private int $speaker = 0;
    private float $turnStart = 0.0;
    private float $turnEnd = 0.0;

    /** @var list<array{0: float, 1: float, 2: list<int>, 3: int}> start, end, nodding listeners, variant */
    private array $slots = [];

    public function __construct(
        public readonly int $seed,
        public readonly float $minTurn = 3.0,
        public readonly float $maxTurn = 8.0,
        public readonly float $gestureGap = 1.2,
        public readonly float $gestureLength = 1.4,
        public readonly float $nodChance = 0.6,
        public readonly float $nodLength = 0.8,
        public readonly int $participants = 2,
    ) {
        if ($minTurn <= 0.0 || $maxTurn < $minTurn || $gestureGap <= 0.0 || $gestureLength <= 0.0 || $participants < 2) {
            throw new \InvalidArgumentException('Conversation timings must be positive, minTurn <= maxTurn, and there are at least two participants.');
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

        $speakerGesture = '';
        $nodders = [];
        $variant = 0;
        foreach ($this->slots as [$start, $end, $nods, $slotVariant]) {
            if ($t >= $start && $t < $end) {
                $speakerGesture = ConversationBeat::GESTURE;
                $variant = $slotVariant;
                $nodAt = $start + ($end - $start) * 0.35;
                if ($t >= $nodAt && $t < $nodAt + $this->nodLength) {
                    $nodders = $nods;
                }
                break;
            }
        }

        return new ConversationBeat($this->speaker, $speakerGesture, $nodders === [] ? '' : ConversationBeat::NOD, $variant, $this->turn, $nodders);
    }

    private function enter(int $turn, float $start): void
    {
        $this->turn = $turn;
        $this->speaker = $this->speakerOf($turn);
        $this->turnStart = $start;
        $length = KeyedRandom::between("conv:{$this->seed}:turn:{$turn}", $this->minTurn, $this->maxTurn);
        $this->turnEnd = $start + $length;
        $this->slots = [];
        $at = $start + KeyedRandom::between("conv:{$this->seed}:{$turn}:lead", 0.3, $this->gestureGap);
        for ($k = 0; $at + $this->gestureLength <= $this->turnEnd; $k++) {
            $key = "conv:{$this->seed}:{$turn}:{$k}";
            $nodders = [];
            for ($p = 0; $p < $this->participants; $p++) {
                if ($p === $this->speaker) {
                    continue;
                }
                // A pair keeps its original key, so a seed gives the course it always gave.
                $nodKey = $this->participants === 2 ? "{$key}:nod" : "{$key}:nod:{$p}";
                if (KeyedRandom::between($nodKey, 0.0, 1.0) < $this->nodChance) {
                    $nodders[] = $p;
                }
            }
            $this->slots[] = [$at, $at + $this->gestureLength, $nodders, KeyedRandom::int("{$key}:variant", 1 << 20)];
            $at += $this->gestureLength + KeyedRandom::between("{$key}:gap", $this->gestureGap, 2.0 * $this->gestureGap);
        }
    }

    /** Who speaks in $turn: alternating for a pair, else drawn among the others than the previous speaker (sequential). */
    private function speakerOf(int $turn): int
    {
        if ($this->participants === 2) {
            return ($turn + ($this->seed & 1)) & 1;
        }
        if ($turn === 0) {
            return KeyedRandom::int("conv:{$this->seed}:first", $this->participants);
        }
        $pick = KeyedRandom::int("conv:{$this->seed}:speaker:{$turn}", $this->participants - 1);

        return $pick >= $this->speaker ? $pick + 1 : $pick;
    }
}
