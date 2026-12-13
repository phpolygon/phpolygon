<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Runtime;

use PHPUnit\Framework\TestCase;
use PHPolygon\ECS\World;
use PHPolygon\Runtime\Heartbeat;
use PHPolygon\Scene\SceneBuilder;

final class HeartbeatTest extends TestCase
{
    protected function tearDown(): void
    {
        Heartbeat::install(null);
    }

    public function testBeatsAreThrottled(): void
    {
        $pulses = 0;
        Heartbeat::install(static function () use (&$pulses): void {
            $pulses++;
        }, 60.0);

        Heartbeat::beat();
        Heartbeat::beat();

        self::assertSame(1, $pulses);
    }

    public function testBuildingASceneServesTheWindow(): void
    {
        $pulses = 0;
        Heartbeat::install(static function () use (&$pulses): void {
            $pulses++;
        }, 0.0);
        $builder = new SceneBuilder();
        $builder->entity('a');
        $builder->entity('b');
        self::assertSame(2, $pulses, 'declaring');

        $builder->materializeAndRelease(new World());

        self::assertSame(4, $pulses, 'materializing');
    }

    public function testAPulseThatBeatsDoesNotRecurse(): void
    {
        $pulses = 0;
        Heartbeat::install(static function () use (&$pulses): void {
            $pulses++;
            Heartbeat::beat();
        }, 0.0);

        Heartbeat::beat();

        self::assertSame(1, $pulses);
    }
}