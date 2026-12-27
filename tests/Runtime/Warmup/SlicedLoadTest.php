<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Runtime\Warmup;

use PHPolygon\Runtime\Warmup\Slice;
use PHPolygon\Runtime\Warmup\SlicedLoad;
use PHPolygon\Runtime\Warmup\WarmupRunner;
use PHPUnit\Framework\TestCase;

/** A progressive load run in slices behind light screens. */
final class SlicedLoadTest extends TestCase
{
    /** @var list<string> */
    private array $ran = [];

    protected function setUp(): void
    {
        $this->ran = [];
    }

    protected function tearDown(): void
    {
        SlicedLoad::holdWhile(null);
        putenv('PHPOLYGON_SPLASH_WORK');
    }

    /** @return \Generator<int, string> two phases, each with a pause point in its work */
    private function build(bool $fail = false): \Generator
    {
        yield 'first';
        $this->ran[] = 'first';
        Slice::point();
        yield 'second';
        if ($fail) {
            throw new \DomainException('broken build');
        }
        $this->ran[] = 'second';
        SlicedLoad::gate();
        $this->ran[] = 'materialized';
    }

    /** @param list<mixed> $phases */
    private function load(\Generator $build, array &$phases = []): SlicedLoad
    {
        return SlicedLoad::start(new WarmupRunner(openEnded: true), $build, static function (mixed $phase) use (&$phases): void {
            $phases[] = $phase;
        }, sliceSeconds: 0.0);
    }

    public function testEveryStepRunsOneSliceAndReportsTheNextPhase(): void
    {
        $phases = [];
        $build = $this->build();
        $build->current();
        $load = $this->load($build, $phases);

        self::assertTrue($load->step(0.0));
        self::assertSame(['first'], $this->ran);
        self::assertFalse($load->done());
        while ($load->step(0.0)) {
        }

        self::assertSame(['first', 'second', 'materialized'], $this->ran);
        self::assertSame(['second'], $phases);
        self::assertTrue($load->done());
        self::assertFalse($build->valid());
    }

    public function testTheGateHoldsTheBuildWhileAScreenAsksForIt(): void
    {
        $holds = true;
        SlicedLoad::holdWhile(static function () use (&$holds): bool {
            return $holds;
        });
        $load = $this->load($this->build());
        for ($i = 0; $i < 6; $i++) {
            self::assertTrue($load->step(0.0));
        }
        self::assertSame(['first', 'second'], $this->ran);

        $holds = false;
        while ($load->step(0.0)) {
        }
        self::assertSame(['first', 'second', 'materialized'], $this->ran);
    }

    public function testOutsideASliceTheGateDoesNotWait(): void
    {
        SlicedLoad::holdWhile(static fn (): bool => true);

        foreach ($this->build() as $phase) {
        }

        self::assertSame(['first', 'second', 'materialized'], $this->ran);
    }

    public function testAFailureOfTheBuildReachesWhoeverSteps(): void
    {
        $load = $this->load($this->build(fail: true));

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('broken build');
        for ($i = 0; $i < 10; $i++) {
            $load->step(0.0);
        }
    }

    public function testTheSplashSwitchTurnsItOff(): void
    {
        self::assertTrue(SlicedLoad::enabled());
        putenv('PHPOLYGON_SPLASH_WORK=0');
        self::assertFalse(SlicedLoad::enabled());
    }
}
