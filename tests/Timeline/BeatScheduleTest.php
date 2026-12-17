<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Timeline;

use InvalidArgumentException;
use PHPolygon\Timeline\Beat;
use PHPolygon\Timeline\BeatSchedule;
use PHPUnit\Framework\TestCase;

final class BeatScheduleTest extends TestCase
{
    /** @return list<Beat> */
    private function beats(): array
    {
        return [
            new Beat('a', 1, 'line.a', 2.0),
            new Beat('b', 1, null, 1.5),
            new Beat('c', 2, 'line.c', 2.0),
        ];
    }

    public function testMinimumsWithoutLineLengths(): void
    {
        $s = new BeatSchedule($this->beats());
        self::assertEqualsWithDelta(5.5, $s->total(), 1e-9);
        self::assertEqualsWithDelta(2.0, $s->start('b'), 1e-9);
        self::assertEqualsWithDelta(3.5, $s->end('b'), 1e-9);
    }

    public function testBeatHoldsForLongLine(): void
    {
        $s = new BeatSchedule($this->beats(), ['line.a' => 5.0, 'line.c' => 0.5]);
        self::assertEqualsWithDelta(0.15 + 5.0 + 0.45, $s->length('a'), 1e-9);
        self::assertEqualsWithDelta(2.0, $s->length('c'), 1e-9, 'short line keeps the minimum');
        self::assertEqualsWithDelta(0.15, $s->voiceCues()['line.a'], 1e-9);
        self::assertEqualsWithDelta($s->start('c') + 0.15, $s->voiceCues()['line.c'], 1e-9);
    }

    public function testLineNeverOverrunsItsBeat(): void
    {
        $s = new BeatSchedule($this->beats(), ['line.a' => 7.3]);
        self::assertLessThanOrEqual($s->start('b'), $s->voiceCues()['line.a'] + 7.3);
    }

    public function testAtReportsBeatAndProgress(): void
    {
        $s = new BeatSchedule($this->beats());
        $at = $s->at(2.75);
        self::assertSame('b', $at['id']);
        self::assertEqualsWithDelta(0.5, $at['p'], 1e-9);
        self::assertSame('c', $s->at(99.0)['id']);
        self::assertEqualsWithDelta(1.0, $s->at(99.0)['p'], 1e-9);
        self::assertSame('a', $s->at(-3.0)['id']);
    }

    public function testGroupStartAndKeyLookup(): void
    {
        $s = new BeatSchedule($this->beats());
        self::assertEqualsWithDelta(3.5, $s->groupStart(2), 1e-9);
        self::assertEqualsWithDelta($s->total(), $s->groupStart(9), 1e-9);
        self::assertSame('c', $s->beatOfKey('line.c'));
        self::assertNull($s->beatOfKey('nope'));
    }

    public function testRejectsDuplicates(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new BeatSchedule([new Beat('x', 1, null, 1.0), new Beat('x', 1, null, 1.0)]);
    }

    public function testRejectsEmpty(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new BeatSchedule([]);
    }
}
