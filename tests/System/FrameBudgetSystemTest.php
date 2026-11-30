<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use Fiber;
use PHPUnit\Framework\TestCase;
use PHPolygon\ECS\World;
use PHPolygon\Runtime\FrameBudgetRunner;
use PHPolygon\System\FrameBudgetSystem;

final class FrameBudgetSystemTest extends TestCase
{
    private string $signature = 'a';
    private int $made = 0;
    private int $slices = 0;

    private function system(bool $perTick = false): FrameBudgetSystem
    {
        return new FrameBudgetSystem(
            fn (): string => $this->signature,
            function (): Fiber {
                $this->made++;

                return new Fiber(function (): void {
                    for ($i = 0; $i < 3; $i++) {
                        $this->slices++;
                        Fiber::suspend();
                    }
                });
            },
            new FrameBudgetRunner(0),
            $perTick,
        );
    }

    public function testRunsOncePerRenderedFrameAndNotOnTicks(): void
    {
        $world = new World();
        $system = $this->system();
        $world->addSystem($system);

        $world->update(0.016);
        self::assertSame(0, $this->made);
        $world->render();
        self::assertSame([1, 0], [$this->made, $this->slices], 'the frame that starts the job does no work');
        self::assertTrue($system->pending());
        $world->update(0.016);
        $world->render();
        self::assertSame(1, $this->slices);
        $world->render();
        $world->render();
        $world->render();
        self::assertSame(3, $this->slices);
        self::assertFalse($system->pending());
    }

    public function testPerTick(): void
    {
        $world = new World();
        $world->addSystem($this->system(perTick: true));

        $world->render();
        self::assertSame(0, $this->made);
        $world->update(0.016);
        $world->update(0.016);
        self::assertSame([1, 1], [$this->made, $this->slices]);
    }

    public function testRestartsWhenTheSignatureChanges(): void
    {
        $world = new World();
        $world->addSystem($this->system());
        $world->render();
        $world->render();
        $this->signature = 'b';
        $world->render();

        self::assertSame([2, 1], [$this->made, $this->slices]);
    }

    public function testClearingTheWorldAbandonsAndStartsAgain(): void
    {
        $world = new World();
        $system = $this->system();
        $world->addSystem($system);
        $world->render();
        $world->clear();
        self::assertFalse($system->pending());
        $world->render();

        self::assertSame(2, $this->made);
    }

    public function testRemovingTheSystemAbandons(): void
    {
        $world = new World();
        $system = $this->system();
        $world->addSystem($system);
        $world->render();
        $system->unregister($world);

        self::assertFalse($system->pending());
    }
}
