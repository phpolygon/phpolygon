<?php

declare(strict_types=1);

namespace PHPolygon\Timeline;

/**
 * Which subtitle belongs to a moment. Pure: the game feeds it the time of its own clock, so pausing,
 * skipping and replaying need nothing here. Draw the answer with {@see \PHPolygon\UI\SubtitleBox}.
 */
final class SubtitleTrack
{
    /** @var list<SubtitleCue> by start time */
    private readonly array $cues;

    /** @param list<SubtitleCue> $cues in any order; where two overlap, the one that started later shows */
    public function __construct(array $cues)
    {
        usort($cues, static fn (SubtitleCue $a, SubtitleCue $b): int => $a->start <=> $b->start);
        $this->cues = $cues;
    }

    /**
     * The spoken lines of a schedule: each starts at its voice cue and lasts as long as its clip in
     * `$lineSeconds`, which may be shorter than the lengths the schedule was built from (one shared
     * timeline for several languages). A line without a known length, as when there are no voice
     * files, stays until its beat ends.
     *
     * @param array<string, float> $lineSeconds spoken key => clip length in seconds
     */
    public static function fromSchedule(BeatSchedule $schedule, array $lineSeconds = []): self
    {
        $cues = [];
        foreach ($schedule->voiceCues() as $key => $start) {
            $key = (string) $key;
            $beat = $schedule->beatOfKey($key);
            $seconds = $lineSeconds[$key] ?? 0.0;
            if ($seconds <= 0.0) {
                $seconds = $beat !== null ? $schedule->end($beat) - $start : 0.0;
            }
            // A beat shorter than its lead-in has no room for a line that has no clip either.
            if ($seconds > 0.0) {
                $cues[] = new SubtitleCue($key, $start, $seconds);
            }
        }

        return new self($cues);
    }

    /** @return list<SubtitleCue> */
    public function cues(): array
    {
        return $this->cues;
    }

    /** The cue on screen at `$t` (start inclusive, end exclusive), null between lines. */
    public function at(float $t): ?SubtitleCue
    {
        $active = null;
        foreach ($this->cues as $cue) {
            if ($cue->start > $t) {
                break;
            }
            if ($t < $cue->end()) {
                $active = $cue;
            }
        }

        return $active;
    }
}
