<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPolygon\Rendering\GpuClass;

final class GpuClassTest extends TestCase
{
    /** @return iterable<string, array{string, int, string, bool}> */
    public static function adapters(): iterable
    {
        yield 'UHD 630' => ['Intel(R) UHD Graphics 630', 0x8086, 'integrated', true];
        yield 'HD 4000' => ['Intel(R) HD Graphics 4000', 0x8086, 'integrated', true];
        yield 'HD family' => ['Intel(R) HD Graphics Family', 0x8086, 'integrated', true];
        yield 'Mesa UHD' => ['Mesa Intel(R) UHD Graphics 620 (KBL GT2)', 0x8086, 'integrated', true];
        yield 'name only, nothing listed' => ['Intel(R) UHD Graphics', 0, 'unknown', true];
        yield 'Iris Xe' => ['Intel(R) Iris(R) Xe Graphics', 0x8086, 'integrated', false];
        yield 'Iris Plus' => ['Intel(R) Iris(R) Plus Graphics 655', 0x8086, 'integrated', false];
        yield 'Arc integrated' => ['Intel(R) Arc(TM) Graphics', 0x8086, 'integrated', false];
        yield 'Arc card' => ['Intel(R) Arc(TM) A770 Graphics', 0x8086, 'discrete', false];
        yield 'unnamed generation' => ['Intel(R) Graphics', 0x8086, 'integrated', false];
        yield 'NVIDIA' => ['NVIDIA GeForce RTX 2080', 0x10DE, 'discrete', false];
        yield 'AMD integrated' => ['AMD Radeon(TM) Graphics', 0x1002, 'integrated', false];
        yield 'software' => ['Microsoft Basic Render Driver', 0x1414, 'software', false];
        yield 'no name' => ['', 0x8086, 'integrated', false];
    }

    #[DataProvider('adapters')]
    public function testIntelEntryLevelIntegrated(string $name, int $vendorId, string $type, bool $expected): void
    {
        self::assertSame($expected, GpuClass::intelEntryLevelIntegrated()->matches(
            ['name' => $name, 'vendorId' => $vendorId, 'type' => $type],
        ));
    }

    public function testAnotherClassTakesItsOwnValues(): void
    {
        $class = new GpuClass('/Example GPU/', vendorId: 0x1234, deviceTypes: ['discrete']);

        self::assertTrue($class->matches(['name' => 'Example GPU 1', 'vendorId' => 0x1234, 'type' => 'discrete']));
        self::assertFalse($class->matches(['name' => 'Example GPU 1', 'vendorId' => 0x9999, 'type' => 'discrete']));
        self::assertFalse($class->matches(['name' => 'Example GPU 1', 'vendorId' => 0x1234, 'type' => 'integrated']));
    }
}
