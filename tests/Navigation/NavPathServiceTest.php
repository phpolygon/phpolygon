<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Navigation;

use PHPolygon\Math\Vec3;
use PHPolygon\Navigation\NavGrid;
use PHPolygon\Navigation\NavPathService;
use PHPolygon\Thread\ParallelCapability;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

class NavPathServiceTest extends TestCase
{
    public function testAnAnswerArrivesAFixedNumberOfTicksAfterTheQuestion(): void
    {
        $grid = $this->wallGrid();
        $from = new Vec3(0.0, 0.0, -8.0);
        $to = new Vec3(0.0, 0.0, 8.0);
        $expected = $grid->findPath($from, $to);
        foreach ([1, 2, 5] as $delay) {
            $service = new NavPathService($grid, delayTicks: $delay, workers: 0);
            $service->request('a', $from, $to);
            for ($tick = 1; $tick < $delay; $tick++) {
                $this->assertSame([], $service->tick());
                $this->assertTrue($service->isPending('a'));
            }
            $this->assertEquals(['a' => $expected], $service->tick());
            $this->assertFalse($service->isPending('a'));
            $this->assertSame([], $service->tick());
        }
    }

    public function testNoWayIsAnAnswerToo(): void
    {
        $grid = new NavGrid(-10.0, -10.0, 10.0, 10.0);
        $grid->blockArea(-10.0, -0.5, 10.0, 0.5);
        $service = new NavPathService($grid, delayTicks: 1, workers: 0);
        $service->request('a', new Vec3(0.0, 0.0, -5.0), new Vec3(0.0, 0.0, 5.0));

        $this->assertSame(['a' => null], $service->tick());
    }

    public function testANewerRequestOfAKeyReplacesTheOlderAndCancelDropsIt(): void
    {
        $grid = $this->wallGrid();
        $service = new NavPathService($grid, delayTicks: 3, workers: 0);
        $from = new Vec3(0.0, 0.0, -8.0);

        $service->request('a', $from, new Vec3(0.0, 0.0, 8.0));
        $service->request('b', $from, new Vec3(8.0, 0.0, 8.0));
        $this->assertSame([], $service->tick());
        $service->request('a', $from, new Vec3(-8.0, 0.0, 8.0));
        $service->request('c', $from, new Vec3(8.0, 0.0, -8.0));
        $service->cancel('c');
        $this->assertFalse($service->isPending('c'));

        $this->assertSame([], $service->tick());
        $this->assertSame(['b'], array_keys($service->tick()), 'the replaced request of a is never delivered');
        $due = $service->tick();
        $this->assertEquals(['a' => $grid->findPath($from, new Vec3(-8.0, 0.0, 8.0))], $due);
    }

    public function testTheSnapshotCarriesTheBlockedCellsAndOnlyChangesCountAsRevisions(): void
    {
        $grid = $this->wallGrid();
        $revision = $grid->revision();
        $grid->blockArea(-6.0, -1.0, 6.0, 1.0);
        $this->assertSame($revision, $grid->revision(), 'blocking blocked cells changes nothing');
        $grid->blockArea(10.0, 10.0, 11.0, 11.0);
        $this->assertSame($revision + 1, $grid->revision());

        $copy = NavGrid::fromSnapshot($grid->snapshot());

        $this->assertSame($grid->revision(), $copy->revision());
        $this->assertSame([$grid->columns, $grid->rows], [$copy->columns, $copy->rows]);
        $this->assertEquals(
            $grid->findPath(new Vec3(0.0, 0.0, -8.0), new Vec3(0.0, 0.0, 8.0)),
            $copy->findPath(new Vec3(0.0, 0.0, -8.0), new Vec3(0.0, 0.0, 8.0)),
        );
    }

    public function testWorkersGiveTheSameAnswersInTheSameTicksAsInline(): void
    {
        if (!ParallelCapability::isAvailable()) {
            $this->markTestSkipped('ext-parallel is not available.');
        }
        foreach ([1, 2] as $delay) {
            $inline = $this->play(new NavPathService($grid = $this->wallGrid(), $delay, workers: 0), $grid);
            $service = new NavPathService($grid = $this->wallGrid(), $delay, workers: 3);
            $this->assertTrue($service->isThreaded());
            $threaded = $this->play($service, $grid);
            $this->assertSame(0, $service->stats()['fallbacks'], 'every batch was answered by a worker');
            $service->shutdown();

            $this->assertEquals($inline, $threaded);
            $this->assertNotSame([], array_merge(...$threaded));
        }
    }

    public function testAnswersNobodyWaitsForAreNotKept(): void
    {
        if (!ParallelCapability::isAvailable()) {
            $this->markTestSkipped('ext-parallel is not available.');
        }
        $grid = new NavGrid(-96.0, -96.0, 96.0, 96.0);
        $grid->blockArea(-96.0, -0.5, 90.0, 0.5);
        $service = new NavPathService($grid, delayTicks: 1, workers: 1);
        $service->start();
        $service->request('a', new Vec3(0.0, 0.0, -90.0), new Vec3(0.0, 0.0, 90.0));
        $service->flush();
        $service->cancel('a');
        $this->assertSame([], $service->tick()); // due at once, the worker is still searching

        // A second request only returns once the worker is through the first one.
        $service->request('b', new Vec3(0.0, 0.0, -10.0), new Vec3(5.0, 0.0, -10.0));
        $this->assertSame(['b'], array_keys($service->tick()));
        $this->assertSame([], (new \ReflectionProperty($service, 'done'))->getValue($service));
        $service->shutdown();
    }

    public function testStartedWorkersAreReadyBeforeTheFirstRequest(): void
    {
        $grid = $this->wallGrid();
        $service = new NavPathService($grid, workers: 2);
        $service->start();
        $service->request('a', new Vec3(0.0, 0.0, -8.0), new Vec3(0.0, 0.0, 8.0));
        $service->flush();

        $this->assertSame([], $service->tick());
        $this->assertEquals(['a' => $grid->findPath(new Vec3(0.0, 0.0, -8.0), new Vec3(0.0, 0.0, 8.0))], $service->tick());
        $service->shutdown();
    }

    public function testAWorkerWithoutTheGridIsCoveredByTheCallingThread(): void
    {
        if (!ParallelCapability::isAvailable()) {
            $this->markTestSkipped('ext-parallel is not available.');
        }
        $grid = $this->wallGrid();
        $from = new Vec3(0.0, 0.0, -8.0);
        $to = new Vec3(0.0, 0.0, 8.0);
        $service = new NavPathService($grid, workers: 1);
        // As after a worker was replaced without the service noticing: it takes the grid to be there.
        (new \ReflectionProperty($service, 'sent'))->setValue($service, [$grid->revision()]);
        $service->request('a', $from, $to);
        $service->tick();

        $this->assertEquals(['a' => $grid->findPath($from, $to)], $service->tick());
        $this->assertSame(1, $service->stats()['fallbacks']);

        $service->request('a', $from, $to);
        $service->tick();
        $this->assertEquals(['a' => $grid->findPath($from, $to)], $service->tick());
        $this->assertSame(1, $service->stats()['fallbacks'], 'the grid was sent again');
        $service->shutdown();
    }

    /**
     * Forty ticks of requests, replacements and a map that changes under way.
     *
     * @return list<array<int|string, list<Vec3>|null>> what each tick delivered
     */
    private function play(NavPathService $service, NavGrid $grid): array
    {
        $random = new Randomizer(new Mt19937(7));
        $point = static fn(): Vec3 => new Vec3($random->getInt(-140, 140) / 10, 0.0, $random->getInt(-140, 140) / 10);
        $delivered = [];
        for ($tick = 0; $tick < 40; $tick++) {
            $delivered[] = $service->tick();
            for ($n = 0; $n < 6; $n++) {
                $service->request('unit' . $random->getInt(0, 11), $point(), $point());
            }
            if ($tick === 15) {
                $grid->blockArea(-15.0, 4.0, 10.0, 5.0);
            }
            if ($tick % 2 === 0) {
                $service->flush();
            }
            if ($tick === 25) {
                $grid->blockArea(-10.0, -6.0, 15.0, -5.0); // after the flush: the sent requests keep the old map
            }
        }

        return $delivered;
    }

    private function wallGrid(): NavGrid
    {
        $grid = new NavGrid(-15.0, -15.0, 15.0, 15.0);
        $grid->blockArea(-6.0, -1.0, 6.0, 1.0);

        return $grid;
    }
}
