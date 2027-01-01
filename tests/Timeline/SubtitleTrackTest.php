<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Timeline;

use InvalidArgumentException;
use PHPolygon\Timeline\Beat;
use PHPolygon\Timeline\BeatSchedule;
use PHPolygon\Timeline\SubtitleCue;
use PHPolygon\Timeline\SubtitleTrack;
use PHPUnit\Framework\TestCase;

final class SubtitleTrackTest extends TestCase
{
    public function testNoCueBeforeBetweenAndAfter(): void
    {
        $track = new SubtitleTrack([new SubtitleCue('a', 1.0, 2.0), new SubtitleCue('b', 5.0, 1.0)]);

        self::assertNull($track->at(0.99));
        self::assertSame('a', $track->at(1.0)?->key);
        self::assertSame('a', $track->at(2.99)?->key);
        self::assertNull($track->at(3.0), 'the end is exclusive');
        self::assertNull($track->at(4.0));
        self::assertSame('b', $track->at(5.5)?->key);
        self::assertNull($track->at(100.0));
    }

    public function testCuesMayBeGivenInAnyOrderAndALaterStartWins(): void
    {
        $track = new SubtitleTrack([new SubtitleCue('late', 2.0, 1.0), new SubtitleCue('long', 0.0, 10.0)]);

        self::assertSame('long', $track->at(1.0)?->key);
        self::assertSame('late', $track->at(2.5)?->key);
        self::assertSame('long', $track->at(3.5)?->key, 'the longer line is still being spoken');
        self::assertSame(['long', 'late'], array_map(static fn (SubtitleCue $c): string => $c->key, $track->cues()));
    }

    public function testProgressRunsFromZeroToOne(): void
    {
        $cue = new SubtitleCue('a', 2.0, 4.0);

        self::assertSame(0.0, $cue->progress(1.0));
        self::assertSame(0.25, $cue->progress(3.0));
        self::assertSame(1.0, $cue->progress(9.0));
        self::assertSame(6.0, $cue->end());
    }

    public function testLinesOfAScheduleStartWithTheirVoiceCueAndLastAsLongAsTheClip(): void
    {
        $schedule = new BeatSchedule(
            [new Beat('one', 1, 'line.one', 10.0), new Beat('silent', 1, null, 2.0), new Beat('two', 1, 'line.two', 6.0)],
            ['line.one' => 12.0, 'line.two' => 3.0],
            leadIn: 0.5,
            tail: 0.5,
        );

        // The clips of the language being spoken are shorter than the shared schedule.
        $track = SubtitleTrack::fromSchedule($schedule, ['line.one' => 8.0]);
        [$one, $two] = $track->cues();

        self::assertSame('line.one', $one->key);
        self::assertSame(0.5, $one->start);
        self::assertSame(8.0, $one->seconds);
        self::assertSame('line.two', $two->key);
        self::assertSame(15.5, $two->start);
        self::assertSame(5.5, $two->seconds, 'without a known length the line stays until its beat ends');
        self::assertNull($track->at(9.0));
    }

    public function testRejectsUnusableCues(): void
    {
        foreach ([['', 0.0, 1.0], ['a', -1.0, 1.0], ['a', 0.0, 0.0], ['a', 0.0, INF]] as [$key, $start, $seconds]) {
            try {
                new SubtitleCue($key, $start, $seconds);
                self::fail("accepted '{$key}' {$start} {$seconds}");
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
        self::assertNull((new SubtitleTrack([]))->at(0.0));
    }
}
