<?php

declare(strict_types=1);

namespace PHPolygon\Tests;

use PHPolygon\Engine;
use PHPolygon\EngineConfig;
use PHPUnit\Framework\TestCase;

/** onRegisterMaterials runs once, before onInit, and the paused-frame hook works inside the real frame loop. */
final class EngineMaterialHookTest extends TestCase
{
    public function testMaterialHookRunsOnceBeforeOnInit(): void
    {
        $engine = new Engine(new EngineConfig(headless: true));
        $order = [];
        $engine->onRegisterMaterials(function (Engine $e) use (&$order): void {
            $order[] = 'materials';
        });
        $engine->onInit(function (Engine $e) use (&$order): void {
            $order[] = 'init';
        });
        $engine->onUpdate(function (Engine $e): void {
            $e->stop();
        });

        $engine->run();

        $this->assertSame(['materials', 'init'], $order);
    }

    public function testMaterialHookRunsWithoutAnOnInit(): void
    {
        $engine = new Engine(new EngineConfig(headless: true));
        $ran = 0;
        $engine->onRegisterMaterials(function () use (&$ran): void {
            $ran++;
        });
        $engine->onUpdate(function (Engine $e): void {
            $e->stop();
        });

        $engine->run();

        $this->assertSame(1, $ran);
    }

    public function testEngineWithoutTheHookRunsAsBefore(): void
    {
        $engine = new Engine(new EngineConfig(headless: true));
        $inited = false;
        $engine->onInit(function () use (&$inited): void {
            $inited = true;
        });
        $engine->onUpdate(function (Engine $e): void {
            $e->stop();
        });

        $engine->run();

        $this->assertTrue($inited);
    }

    public function testPausedFrameHookRunsInTheRealLoopAndCanResume(): void
    {
        $engine = new Engine(new EngineConfig(headless: true));
        $updates = 0;
        $pausedFrames = 0;
        $engine->onUpdate(function (Engine $e) use (&$updates): void {
            $updates++;
            if ($updates === 2) {
                $e->pause(); // from here no onUpdate runs
            }
            if ($updates >= 4) {
                $e->stop();
            }
        });
        $engine->onPausedFrame(function (Engine $e) use (&$pausedFrames): void {
            if (++$pausedFrames >= 3) {
                $e->resume();
            }
        });

        $engine->run();

        $this->assertGreaterThanOrEqual(3, $pausedFrames, 'paused frames reached the hook');
        $this->assertSame(4, $updates, 'resuming from the hook brought the updates back');
    }
}
