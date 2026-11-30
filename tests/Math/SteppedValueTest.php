<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Math;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPolygon\Math\SteppedValue;

final class SteppedValueTest extends TestCase
{
    /** @return iterable<string, array{int, int, int, int, int, int}> expected, current, steps, step, min, max */
    public static function cases(): iterable
    {
        yield 'up from a multiple' => [15000, 10000, 1, 5000, 5000, 100000];
        yield 'down from a multiple' => [5000, 10000, -1, 5000, 5000, 100000];
        yield 'up from between' => [10000, 7300, 1, 5000, 5000, 100000];
        yield 'down from between' => [5000, 7300, -1, 5000, 5000, 100000];
        yield 'two steps up from between' => [15000, 7300, 2, 5000, 5000, 100000];
        yield 'clamped at the top' => [98200, 97000, 1, 5000, 5000, 98200];
        yield 'down from the odd top' => [95000, 98200, -1, 5000, 5000, 98200];
        yield 'clamped at the bottom' => [5000, 5000, -1, 5000, 5000, 100000];
        yield 'max below the step' => [3200, 3200, -1, 5000, 5000, 3200];
        yield 'max below the minimum, up' => [3200, 0, 1, 5000, 5000, 3200];
        yield 'step below the minimum' => [10, 12, -3, 2, 10, 20];
        yield 'single steps' => [3, 2, 1, 1, 0, 8];
        yield 'no step only clamps' => [7300, 7300, 0, 5000, 0, 100000];
        yield 'no step, out of range' => [100, 7300, 0, 5000, 0, 100];
        yield 'negative values up' => [-5, -7, 1, 5, -100, 100];
        yield 'negative values down' => [-10, -7, -1, 5, -100, 100];
        yield 'near the integer limit' => [PHP_INT_MAX, PHP_INT_MAX - 1, 1, 1000, 0, PHP_INT_MAX];
        yield 'near the lower integer limit' => [PHP_INT_MIN, PHP_INT_MIN + 1, -1, 1000, PHP_INT_MIN, 0];
        yield 'a huge number of steps' => [100, 5, PHP_INT_MAX, 7, 0, 100];
    }

    #[DataProvider('cases')]
    public function testStep(int $expected, int $current, int $steps, int $step, int $min, int $max): void
    {
        self::assertSame($expected, SteppedValue::step($current, $steps, $step, $min, $max));
    }

    public function testAStepBelowOneIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SteppedValue::step(1, 1, 0);
    }
}
