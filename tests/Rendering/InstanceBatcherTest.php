<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\TestCase;
use PHPolygon\Math\Mat4;
use PHPolygon\Rendering\BatchBounds;
use PHPolygon\Rendering\InstanceBatcher;

final class InstanceBatcherTest extends TestCase
{
    public function testTheMatrixIsTranslationTimesYawTimesPitch(): void
    {
        foreach ([[0.0, 0.0], [1.234, 0.0], [-2.5, 0.6], [3.9, -1.1], [0.0, 0.4]] as [$yaw, $pitch]) {
            $batcher = new InstanceBatcher();
            $batcher->add('mesh', 'paint', 4.0, 0.9, -1.0, $yaw, $pitch);
            $expected = Mat4::translation(4.0, 0.9, -1.0)
                ->multiply(Mat4::rotationY($yaw))
                ->multiply(Mat4::rotationX($pitch))
                ->toArray();
            $actual = $batcher->commands()[0]->flatMatrices;
            self::assertCount(16, $actual);
            foreach ($expected as $i => $value) {
                self::assertEqualsWithDelta($value, $actual[$i], 1e-12, "yaw $yaw pitch $pitch element $i");
            }
        }
    }

    public function testOneDrawPerMeshAndMaterialInOrderOfFirstUse(): void
    {
        $batcher = new InstanceBatcher();
        $batcher->add('a', 'red', 0.0, 0.0, 0.0);
        $batcher->add('b', 'red', 1.0, 0.0, 0.0);
        $batcher->add('a', 'red', 2.0, 0.0, 0.0);
        $batcher->add('a', 'blue', 3.0, 0.0, 0.0);

        $commands = $batcher->commands();

        self::assertSame(
            [['a', 'red', 2], ['b', 'red', 1], ['a', 'blue', 1]],
            array_map(static fn ($c): array => [$c->meshId, $c->materialId, $c->instanceCount], $commands),
        );
        self::assertSame(2.0, $commands[0]->flatMatrices[28]);
    }

    public function testDefaultsAreThoseOfTheDrawCommand(): void
    {
        $batcher = new InstanceBatcher();
        $batcher->add('a', 'red', 0.0, 0.0, 0.0);
        $command = $batcher->commands()[0];

        self::assertFalse($command->isStatic);
        self::assertNull($command->staticKey);
        self::assertTrue($command->castShadows);
        self::assertNull($command->bounds);
    }

    public function testAStaticKeyIsUniquePerPair(): void
    {
        $batcher = new InstanceBatcher();
        $batcher->add('a', 'red', 0.0, 0.0, 0.0);
        $batcher->add('b', 'red', 0.0, 0.0, 0.0);
        $commands = $batcher->commands('props', false, BatchBounds::unbounded());

        self::assertSame(['props|a|red', 'props|b|red'], [$commands[0]->staticKey, $commands[1]->staticKey]);
        self::assertTrue($commands[0]->isStatic);
        self::assertFalse($commands[0]->castShadows);
        self::assertTrue($commands[0]->bounds?->isUnbounded());
    }

    public function testNothingCollectedNothingDrawn(): void
    {
        self::assertSame([], (new InstanceBatcher())->commands());
    }
}
