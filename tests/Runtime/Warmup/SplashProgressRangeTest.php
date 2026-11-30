<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Runtime\Warmup;

use PHPUnit\Framework\TestCase;
use PHPolygon\Engine;

/** How the splash bar is shared between the material warm-up and the warm-up tasks. */
final class SplashProgressRangeTest extends TestCase
{
    /** @return array{float, float} */
    private static function range(float $progress, bool $tasksRemain): array
    {
        /** @var array{float, float} $range */
        $range = (new \ReflectionMethod(Engine::class, 'materialWarmRange'))->invoke(null, $progress, $tasksRemain);

        return $range;
    }

    public function testWarmupTasksGetTheirOwnStretchOfTheBar(): void
    {
        self::assertSame([0.5, 0.90], self::range(0.5, true));
        self::assertSame([0.5, 0.98], self::range(0.5, false));
    }

    public function testTheBarNeverMovesBackwards(): void
    {
        self::assertSame([0.95, 0.95], self::range(0.95, true));
        self::assertSame([0.97, 0.98], self::range(1.0, false));
    }
}
