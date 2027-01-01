<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Motion;

use InvalidArgumentException;
use PHPolygon\Motion\RingSlot;
use PHPolygon\Motion\SegmentRing;
use PHPUnit\Framework\TestCase;

final class SegmentRingTest extends TestCase
{
    public function testAFixedPoolCoversTheStretchAroundTheVehicle(): void
    {
        $ring = new SegmentRing(count: 4, segmentLength: 10.0, behind: 10.0);

        $slots = $ring->slots(25.0);

        self::assertSame([0, 1, 2, 3], array_map(static fn (RingSlot $s): int => $s->slot, $slots));
        self::assertSame([4, 1, 2, 3], array_map(static fn (RingSlot $s): int => $s->index, $slots));
        self::assertSame([40.0, 10.0, 20.0, 30.0], array_map(static fn (RingSlot $s): float => $s->distance, $slots));
    }

    public function testASlotKeepsItsSegmentUntilThatSegmentHasPassed(): void
    {
        $ring = new SegmentRing(count: 4, segmentLength: 10.0, behind: 10.0);
        $previous = $ring->slots(0.0);

        for ($travelled = 0.5; $travelled <= 200.0; $travelled += 0.5) {
            $slots = $ring->slots($travelled);
            foreach ($slots as $i => $slot) {
                if ($slot->index !== $previous[$i]->index) {
                    self::assertSame($previous[$i]->index + 4, $slot->index, 'a slot only jumps a full ring ahead');
                    self::assertLessThanOrEqual($travelled - 10.0, $previous[$i]->distance + 10.0, 'it left the window');
                }
            }
            $previous = $slots;
        }
    }

    public function testTheSameDistanceGivesTheSameSlotsHoweverItWasReached(): void
    {
        $ring = new SegmentRing(count: 5, segmentLength: 7.5, behind: 12.0);
        $ring->slots(900.0);

        self::assertEquals((new SegmentRing(5, 7.5, 12.0))->slots(3.0), $ring->slots(3.0));
        self::assertSame(-2, min(array_map(static fn (RingSlot $s): int => $s->index, $ring->slots(3.0))));
    }

    public function testSegmentsOutsideTheStretchAreHiddenNotPiledUp(): void
    {
        $ring = new SegmentRing(count: 4, segmentLength: 10.0, behind: 10.0, from: 0.0, to: 30.0);

        $visible = static function (float $travelled) use ($ring): array {
            $out = [];
            foreach ($ring->slots($travelled) as $slot) {
                if ($slot->visible) {
                    $out[] = $slot->index;
                }
            }
            sort($out);

            return $out;
        };

        self::assertSame([0, 1, 2], $visible(0.0));
        self::assertSame([1, 2], $visible(25.0));
        self::assertSame([], $visible(80.0));
    }

    public function testRejectsAnUnusableRing(): void
    {
        foreach ([[0, 10.0, 0.0], [4, 0.0, 0.0], [4, 10.0, -1.0]] as [$count, $length, $behind]) {
            try {
                new SegmentRing($count, $length, $behind);
                self::fail("accepted {$count} {$length} {$behind}");
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }
}
