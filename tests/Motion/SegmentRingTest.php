<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Motion;

use InvalidArgumentException;
use PHPolygon\Math\Polyline;
use PHPolygon\Math\Vec3;
use PHPolygon\Motion\PassingTrack;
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

    public function testAFittedRingCoversAnyStretchFromEndToEnd(): void
    {
        $ring = SegmentRing::fitted(count: 12, longestSegment: 8.0, behind: 16.0, from: 3.0, to: 53.6);

        self::assertEqualsWithDelta(50.6 / 7.0, $ring->segmentLength(), 1e-9);
        $shown = array_values(array_filter($ring->slots(53.6), static fn (RingSlot $s): bool => $s->visible));
        $ends = array_map(static fn (RingSlot $s): float => $s->distance + $ring->segmentLength(), $shown);
        self::assertEqualsWithDelta(53.6, max($ends), 1e-9, 'no gap before the destination');
        $atStart = array_filter($ring->slots(3.0), static fn (RingSlot $s): bool => $s->visible);
        self::assertEqualsWithDelta(3.0, min(array_map(static fn (RingSlot $s): float => $s->distance, $atStart)), 1e-9);
    }

    public function testRingAndTrackTogetherBuildAJoinedTunnel(): void
    {
        $track = new PassingTrack(new Polyline([0.0, 0.0, 0.0, 0.0, 6.0, 30.0, 0.0, 6.0, 50.0]), wheelbase: 4.0);
        $ring = SegmentRing::fitted(count: 12, longestSegment: 8.0, behind: 24.0, from: 0.0, to: $track->length());
        $length = $ring->segmentLength();

        foreach ([0.0, 17.3, 30.5, $track->length()] as $travelled) {
            $view = $track->at($travelled);
            $shown = [];
            foreach ($ring->slots($travelled) as $slot) {
                if ($slot->visible) {
                    [$position, $rotation] = $track->piece($slot->distance, $length);
                    $shown[$slot->index] = [$view->point($position), $view->turn($rotation), $position];
                }
            }
            ksort($shown);
            $previous = null;
            foreach ($shown as [$position, $rotation]) {
                if ($previous !== null) {
                    $end = $previous[1]->rotateVec3(new Vec3(0.0, 0.0, $length));
                    $gap = new Vec3(
                        $previous[0]->x + $end->x - $position->x,
                        $previous[0]->y + $end->y - $position->y,
                        $previous[0]->z + $end->z - $position->z,
                    );
                    self::assertLessThan(0.05, $gap->length(), "pieces meet at {$travelled}");
                }
                $previous = [$position, $rotation];
            }
            if ($travelled === $track->length()) {
                foreach ($shown as [$position, , $authored]) {
                    self::assertEqualsWithDelta([$authored->x, $authored->y, $authored->z], [$position->x, $position->y, $position->z], 1e-9);
                }
            }
        }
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
