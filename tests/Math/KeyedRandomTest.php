<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Math;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use PHPolygon\Math\KeyedRandom;

final class KeyedRandomTest extends TestCase
{
    public function testValuesArePinnedToTheKey(): void
    {
        // The first 48 bits of xxh64: changing the function would change every scattered look.
        foreach (['', 'a', 'seed:lamp:3'] as $key) {
            $expected = (int) (hexdec(substr(hash('xxh64', $key), 0, 12)) % 1000);
            self::assertSame($expected, KeyedRandom::int($key, 1000));
        }
        self::assertSame(KeyedRandom::int('a', 1000), KeyedRandom::int('a', 1000));
    }

    public function testKnownValues(): void
    {
        // xxh64('') = ef46db3751d8e999
        self::assertSame(0xef46db3751d8 % 1000000, KeyedRandom::int('', 1000000));
    }

    public function testIntStaysBelowTheBound(): void
    {
        $seen = [];
        for ($i = 0; $i < 500; $i++) {
            $value = KeyedRandom::int("k$i", 5);
            self::assertGreaterThanOrEqual(0, $value);
            self::assertLessThan(5, $value);
            $seen[$value] = true;
        }
        self::assertCount(5, $seen);
        self::assertSame(0, KeyedRandom::int('anything', 1));
    }

    public function testBetweenStaysInRange(): void
    {
        for ($i = 0; $i < 200; $i++) {
            $value = KeyedRandom::between("k$i", -0.4, 0.4);
            self::assertGreaterThanOrEqual(-0.4, $value);
            self::assertLessThanOrEqual(0.4, $value);
        }
        self::assertSame(-0.4 + 0.8 * KeyedRandom::int('x', 10001) / 10000, KeyedRandom::between('x', -0.4, 0.4));
    }

    public function testABoundBelowOneIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        KeyedRandom::int('k', 0);
    }
}
