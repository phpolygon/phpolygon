<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Transport;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPolygon\Transport\RouteEnd;
use PHPolygon\Transport\RouteTimetable;

final class RouteTimetableTest extends TestCase
{
    public function testStopsAreDwelledAtForExactlyTheirSeconds(): void
    {
        $plan = new RouteTimetable(10.0, [[4.0, 3.0]], 2.0);

        self::assertEqualsWithDelta(2.0, $plan->sample(1.0)->distance, 1e-9);
        self::assertNull($plan->sample(1.999)->stopIndex);
        $arrived = $plan->sample(2.0);
        self::assertSame(0, $arrived->stopIndex);
        self::assertEqualsWithDelta(4.0, $arrived->distance, 1e-9);
        self::assertEqualsWithDelta(3.0, $arrived->dwellLeft, 1e-9);
        self::assertSame(0, $plan->sample(4.999)->stopIndex);
        self::assertNull($plan->sample(5.0)->stopIndex);
        self::assertEqualsWithDelta(6.0, $plan->sample(6.0)->distance, 1e-9);
        $end = $plan->sample(100.0);
        self::assertTrue($end->finished);
        self::assertEqualsWithDelta(10.0, $end->distance, 1e-9);
        self::assertEqualsWithDelta(10.0, $end->travel, 1e-9);
    }

    public function testAccelerationStartsAndEndsAtRestWithoutJumps(): void
    {
        $plan = new RouteTimetable(10.0, [], 2.0, 1.0);

        // 2 s up to speed (2 m), 3 s cruising (6 m), 2 s braking (2 m).
        self::assertEqualsWithDelta(7.0, $plan->period(), 1e-9);
        self::assertEqualsWithDelta(0.5, $plan->sample(1.0)->distance, 1e-9);
        self::assertEqualsWithDelta(5.0, $plan->sample(3.5)->distance, 1e-9);
        self::assertEqualsWithDelta(9.5, $plan->sample(6.0)->distance, 1e-9);
        $last = 0.0;
        for ($t = 0.0; $t <= 7.5; $t += 0.01) {
            $distance = $plan->sample($t)->distance;
            self::assertGreaterThanOrEqual($last - 1e-9, $distance);
            self::assertLessThanOrEqual($last + 2.0 * 0.01 + 1e-9, $distance);
            $last = $distance;
        }
    }

    public function testPingPongServesTheStopsInReverseOnTheWayBack(): void
    {
        $plan = new RouteTimetable(10.0, [[0.0, 1.0], [5.0, 1.0], [10.0, 1.0]], 5.0, 0.0, RouteEnd::PingPong);

        $seen = [];
        for ($t = 0.0; $t < 2 * $plan->period() - 1e-6; $t += 0.5) {
            $index = $plan->sample($t)->stopIndex;
            if ($index !== null && ($seen === [] || $seen[count($seen) - 1] !== $index)) {
                $seen[] = $index;
            }
        }
        self::assertSame([0, 1, 2, 1, 0, 1, 2, 1], $seen);
        self::assertFalse($plan->sample(5.5)->forward);
        self::assertEqualsWithDelta(20.0, $plan->sample($plan->period())->travel, 1e-9);
    }

    public function testALoopStartsAtItsFirstStopAndGoesRound(): void
    {
        $plan = new RouteTimetable(12.0, [[9.0, 1.0], [3.0, 1.0]], 3.0, 0.0, RouteEnd::Loop);

        self::assertSame(1, $plan->sample(0.0)->stopIndex);
        self::assertEqualsWithDelta(3.0, $plan->sample(0.0)->distance, 1e-9);
        self::assertSame(0, $plan->sample(3.0)->stopIndex);
        self::assertEqualsWithDelta(0.0, $plan->sample(5.0)->distance, 1e-9);
        self::assertEqualsWithDelta(6.0, $plan->period(), 1e-9);
    }

    public function testALoopWithoutStopsCruises(): void
    {
        $plan = new RouteTimetable(8.0, [], 2.0, 1.0, RouteEnd::Loop);

        self::assertEqualsWithDelta(2.0, $plan->sample(5.0)->distance, 1e-9);
        self::assertSame(INF, $plan->sample(5.0)->toNextStop);
    }

    /** @return iterable<string, array{RouteEnd}> */
    public static function ends(): iterable
    {
        yield 'once' => [RouteEnd::Once];
        yield 'loop' => [RouteEnd::Loop];
        yield 'ping pong' => [RouteEnd::PingPong];
    }

    #[DataProvider('ends')]
    public function testARouteOfNoLengthStandsStill(RouteEnd $end): void
    {
        $sample = (new RouteTimetable(0.0, [[0.0, 1.0]], 2.0, 0.0, $end))->sample(3.0);

        self::assertTrue($sample->finished);
        self::assertSame(0.0, $sample->distance);
    }
}
