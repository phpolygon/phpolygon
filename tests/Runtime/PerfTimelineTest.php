<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Runtime;

use PHPolygon\Runtime\PerfProfiler;
use PHPolygon\Runtime\PerfTimeline;
use PHPUnit\Framework\TestCase;

final class PerfTimelineTest extends TestCase
{
    protected function setUp(): void
    {
        putenv('PHPOLYGON_PROFILE=1');
        PerfProfiler::reset();
    }

    protected function tearDown(): void
    {
        PerfProfiler::stopTimeline();
        putenv('PHPOLYGON_PROFILE');
        PerfProfiler::reset();
    }

    public function testItRecordsNestedSectionsPerFrameWithDepthAndOrder(): void
    {
        PerfProfiler::startTimeline(frames: 2, skip: 0);
        PerfProfiler::frameMark();
        PerfProfiler::begin('a');
        PerfProfiler::begin('b');
        PerfProfiler::end();
        PerfProfiler::end();
        PerfProfiler::frameMark();
        PerfProfiler::begin('c');
        PerfProfiler::end();
        PerfProfiler::frameMark();

        $t = PerfProfiler::stopTimeline();
        self::assertCount(2, $t['frames']);
        self::assertSame(['b', 'a', 'c'], array_column($t['events'], 'name'));
        self::assertSame([1, 0, 0], array_column($t['events'], 'depth'));
        self::assertSame([0, 0, 1], array_column($t['events'], 'frame'));
        [$b, $a] = $t['events'];
        self::assertGreaterThanOrEqual($a['start'], $b['start']);
        self::assertLessThanOrEqual($a['end'], $b['end']);
        self::assertGreaterThanOrEqual($t['frames'][0]['start'], $a['start']);
        self::assertLessThanOrEqual($t['frames'][0]['end'], $a['end']);
    }

    public function testItSkipsWarmUpFramesAndStopsAtTheLimit(): void
    {
        PerfProfiler::startTimeline(frames: 1, skip: 2);
        foreach (['skipped1', 'skipped2', 'kept', 'late'] as $name) {
            PerfProfiler::frameMark();
            PerfProfiler::begin($name);
            PerfProfiler::end();
        }
        PerfProfiler::frameMark();

        $t = PerfProfiler::stopTimeline();
        self::assertSame(['kept'], array_column($t['events'], 'name'));
        self::assertCount(1, $t['frames']);
    }

    public function testNothingIsRecordedWithoutStartingTheTimeline(): void
    {
        PerfProfiler::frameMark();
        PerfProfiler::begin('a');
        PerfProfiler::end();
        self::assertSame(['frames' => [], 'events' => []], PerfProfiler::stopTimeline());
    }

    public function testItWritesTheAnalysisAndTheRawEventsAsJson(): void
    {
        $ms = 1_000_000;
        $timeline = [
            'frames' => [['start' => 0, 'end' => 10 * $ms]],
            'events' => [['frame' => 0, 'name' => 'a', 'start' => 0, 'end' => 4 * $ms, 'depth' => 0]],
        ];
        $path = sys_get_temp_dir() . '/timeline-' . getmypid() . '.json';
        try {
            PerfTimeline::write($timeline, $path);
            $analysis = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            $raw = json_decode((string) file_get_contents($path . '.raw.json'), true, flags: JSON_THROW_ON_ERROR);
        } finally {
            @unlink($path);
            @unlink($path . '.raw.json');
        }
        self::assertIsArray($analysis);
        self::assertIsArray($raw);
        self::assertSame(1, $analysis['frames']);
        $uncovered = $analysis['uncoveredMs'];
        self::assertIsArray($uncovered);
        self::assertEqualsWithDelta(6.0, $uncovered['median'], 1e-9);
        $events = $raw['events'];
        self::assertIsArray($events);
        $first = $events[0];
        self::assertIsArray($first);
        self::assertSame('a', $first['name']);
    }

    public function testAnalysisSeparatesSelfTimeFromTheGapsNoSectionCovers(): void
    {
        $ms = 1_000_000;
        $timeline = [
            'frames' => [['start' => 0, 'end' => 20 * $ms]],
            'events' => [
                ['frame' => 0, 'name' => 'child', 'start' => 1 * $ms, 'end' => 5 * $ms, 'depth' => 1],
                ['frame' => 0, 'name' => 'parent', 'start' => 0, 'end' => 6 * $ms, 'depth' => 0],
                ['frame' => 0, 'name' => 'later', 'start' => 8 * $ms, 'end' => 10 * $ms, 'depth' => 0],
            ],
        ];

        $r = PerfTimeline::analyse($timeline);
        self::assertEqualsWithDelta(20.0, $r['frameMs']['median'], 1e-9);
        self::assertEqualsWithDelta(8.0, $r['coveredMs']['median'], 1e-9);
        self::assertEqualsWithDelta(12.0, $r['uncoveredMs']['median'], 1e-9);
        self::assertEqualsWithDelta(2.0, $r['selfMs']['parent'], 1e-9);
        self::assertEqualsWithDelta(4.0, $r['selfMs']['child'], 1e-9);
        // gaps, largest first: after 'later' to the frame end (10..20), after 'parent' (6..8)
        self::assertSame(['later', 'parent'], array_column($r['gaps'], 'after'));
        self::assertEqualsWithDelta(10.0, $r['gaps'][0]['ms'], 1e-9);
        self::assertSame('(frame end)', $r['gaps'][0]['before']);
        self::assertEqualsWithDelta(2.0, $r['gaps'][1]['ms'], 1e-9);
        self::assertSame('later', $r['gaps'][1]['before']);
    }
}
