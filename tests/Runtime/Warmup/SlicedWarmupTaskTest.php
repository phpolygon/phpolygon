<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Runtime\Warmup;

use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Runtime\Warmup\CallbackWarmupTask;
use PHPolygon\Runtime\Warmup\Slice;
use PHPolygon\Runtime\Warmup\SlicedWarmupTask;
use PHPolygon\Runtime\Warmup\WarmupRunner;
use PHPolygon\Scene\SceneBuilder;
use PHPUnit\Framework\TestCase;

final class SlicedWarmupTaskTest extends TestCase
{
    private float $now = 0.0;

    /** @var list<string> */
    private array $ran = [];

    protected function setUp(): void
    {
        $this->now = 0.0;
        $this->ran = [];
    }

    private function runner(bool $openEnded = false): WarmupRunner
    {
        return new WarmupRunner(fn(): float => $this->now, null, $openEnded);
    }

    /** A sliced task of $items pieces of 3 ms each, with a pause point after every piece; slices of 7 ms. */
    private function pieces(string $id, int $items): SlicedWarmupTask
    {
        return new SlicedWarmupTask($id, function () use ($id, $items): void {
            for ($i = 1; $i <= $items; $i++) {
                $this->now += 0.003;
                $this->ran[] = $id . $i;
                Slice::point();
            }
        }, sliceSeconds: 0.007, clock: fn(): float => $this->now);
    }

    public function testAPointOutsideASlicedTaskDoesNothing(): void
    {
        Slice::point();
        $fiber = new \Fiber(static function (): string {
            Slice::point();
            return 'through';
        });
        $fiber->start();

        $this->assertTrue($fiber->isTerminated());
    }

    public function testTheWorkPausesWhenItsSliceIsUsedAndGoesOnWhereItStopped(): void
    {
        $r = $this->runner();
        $r->add($this->pieces('a', 5));

        $this->assertTrue($r->step(0.0));
        $this->assertSame(['a1', 'a2', 'a3'], $this->ran);
        $this->assertFalse($r->step(0.0));
        $this->assertSame(['a1', 'a2', 'a3', 'a4', 'a5'], $this->ran);
        $this->assertSame(WarmupRunner::DONE, $r->results()['a']['status']);
    }

    public function testWorkThatWaitsHandsTheFrameBackAtOnce(): void
    {
        $this->assertFalse(Slice::pause());
        $r = $this->runner();
        $r->add(new SlicedWarmupTask('a', function (): void {
            $this->ran[] = 'before';
            $this->ran[] = Slice::pause() ? 'paused' : 'not paused';
        }, sliceSeconds: 100.0, clock: fn(): float => $this->now));

        $this->assertTrue($r->step(0.0));
        $this->assertSame(['before'], $this->ran);
        $this->assertFalse($r->step(0.0));
        $this->assertSame(['before', 'paused'], $this->ran);
    }

    public function testAnUninterruptedStretchDoesNotPause(): void
    {
        $r = $this->runner();
        $r->add(new SlicedWarmupTask('a', function (): void {
            $value = Slice::uninterrupted(function (): string {
                $this->now += 1.0;
                Slice::point();
                $this->ran[] = Slice::pause() ? 'paused' : 'held';
                return 'result';
            });
            $this->ran[] = $value;
            Slice::point();
            $this->ran[] = 'after';
        }, sliceSeconds: 0.007, clock: fn(): float => $this->now));

        $this->assertTrue($r->step(0.0));
        $this->assertSame(['held', 'result'], $this->ran);
        $this->assertFalse($r->step(0.0));
        $this->assertSame(['held', 'result', 'after'], $this->ran);
    }

    public function testAFiberOfTheWorkItselfIsNotPaused(): void
    {
        $r = $this->runner();
        $inner = null;
        $r->add(new SlicedWarmupTask('a', function () use (&$inner): void {
            $inner = new \Fiber(function (): void {
                $this->now += 1.0;
                Slice::point();
            });
            $inner->start();
        }, sliceSeconds: 0.007, clock: fn(): float => $this->now));

        $this->assertFalse($r->step(0.0));
        $this->assertInstanceOf(\Fiber::class, $inner);
        $this->assertTrue($inner->isTerminated());
    }

    public function testAFailureAfterAPauseEndsOnlyThatTask(): void
    {
        $r = $this->runner();
        $r->add(new SlicedWarmupTask('a', function (): void {
            $this->now += 0.01;
            Slice::point();
            throw new \RuntimeException('broken');
        }, sliceSeconds: 0.007, clock: fn(): float => $this->now));
        $r->add($this->pieces('b', 1));
        $r->drain();

        $this->assertSame(WarmupRunner::FAILED, $r->results()['a']['status']);
        $this->assertStringContainsString('broken', (string) $r->results()['a']['error']);
        $this->assertSame(['b1'], $this->ran);
    }

    public function testCancellingUnwindsAPausedTask(): void
    {
        $r = $this->runner();
        $r->add(new SlicedWarmupTask('a', function (): void {
            try {
                $this->now += 0.01;
                Slice::point();
            } finally {
                $this->ran[] = 'cleaned';
            }
        }, sliceSeconds: 0.007, clock: fn(): float => $this->now));
        $r->step(0.0);
        $r->cancel();

        $this->assertSame(['cleaned'], $this->ran);
        Slice::point();
    }

    public function testDeclaringAnEntityAndRegisteringAMeshArePausePoints(): void
    {
        $r = $this->runner();
        $r->add(new SlicedWarmupTask('a', function (): void {
            $builder = new SceneBuilder();
            $this->now += 0.01;
            $builder->entity('one');
            $this->ran[] = 'entity';
            $this->now += 0.01;
            MeshRegistry::register('slice_test_box', BoxMesh::generate(1.0, 1.0, 1.0));
            $this->ran[] = 'mesh';
        }, sliceSeconds: 0.007, clock: fn(): float => $this->now));

        $this->assertTrue($r->step(0.0));
        $this->assertSame([], $this->ran);
        $this->assertTrue($r->step(0.0));
        $this->assertSame(['entity'], $this->ran);
        $this->assertFalse($r->step(0.0));
        $this->assertSame(['entity', 'mesh'], $this->ran);
    }

    public function testFinishRunsAHalfDoneTaskToItsEndAndNoFurther(): void
    {
        $r = $this->runner();
        $r->add($this->pieces('a', 5));
        $r->add($this->pieces('b', 7));
        $r->add($this->pieces('c', 1));
        $r->step(0.0);

        $this->assertTrue($r->finish('b'));
        $this->assertSame(12, count($this->ran));
        $this->assertFalse($r->finished());
        $this->assertTrue($r->finish('a'));
        $this->assertFalse($r->finish('unknown'));
        $this->assertSame(12, count($this->ran));
    }

    public function testFinishSaysSoWhenTheTaskFailed(): void
    {
        $r = $this->runner();
        $r->add(new CallbackWarmupTask('a', static function (): void {
            throw new \RuntimeException('broken');
        }));

        $this->assertFalse($r->finish('a'));
    }

    public function testAnOpenEndedRunnerTakesTasksAfterItStarted(): void
    {
        $r = $this->runner(openEnded: true);
        $r->add($this->pieces('a', 1));
        $r->drain();
        $this->assertTrue($r->finished());

        $r->add($this->pieces('b', 1));
        $this->assertFalse($r->finished());
        $this->assertTrue($r->finish('b'));
        $this->assertSame(['a1', 'b1'], $this->ran);
    }
}
