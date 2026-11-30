<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering\Quality;

use PHPolygon\Engine;
use PHPolygon\EngineConfig;
use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\GraphicsSettingsManager;
use PHPolygon\Rendering\Quality\AdaptiveTierStack;
use PHPolygon\Rendering\Quality\CalibrationFloor;
use PHPolygon\Rendering\Quality\HostLoadProbe;
use PHPolygon\Rendering\Quality\QualityMode;
use PHPolygon\Rendering\Quality\ShaderQuality;
use PHPolygon\Rendering\Quality\SystemLoadProbe;
use PHPUnit\Framework\TestCase;

/** Calibration floor, load check, deferral and the path of graphics.json (6b / 6c of the hook round). */
final class CalibrationPolicyTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phpolygon_calpol_' . uniqid();
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    private function file(): string
    {
        return $this->dir . DIRECTORY_SEPARATOR . 'graphics.json';
    }

    private function engine(EngineConfig $config): Engine
    {
        return new Engine($config);
    }

    private function config(float $targetFps = 60.0, ?CalibrationFloor $floor = null, ?SystemLoadProbe $probe = null, bool $defer = false): EngineConfig
    {
        return new EngineConfig(
            headless: true,
            skipSplash: true,
            firstLaunchCalibration: true,
            graphicsSettingsPath: $this->file(),
            calibrationFloor: $floor,
            calibrationLoadProbe: $probe,
            deferCalibration: $defer,
        );
    }

    private function probe(?float $busy): SystemLoadProbe
    {
        return new class($busy) implements SystemLoadProbe {
            public int $calls = 0;

            public function __construct(public ?float $value) {}

            public function settleSeconds(): float
            {
                return 0.0;
            }

            public function busy(): ?float
            {
                $this->calls++;

                return $this->value;
            }
        };
    }

    public function testFloorStopsTheStackAtTheMinimumRenderScaleAndNeverGoesUnlit(): void
    {
        $floor = new CalibrationFloor(minRenderScale: 0.75, allowUnlit: false);
        $s = new GraphicsSettings();
        $seen = [];
        for ($i = 0; $i < 200 && ($s = AdaptiveTierStack::downgrade($s, $floor)) !== null; $i++) {
            $seen[] = $s;
        }
        $this->assertNotEmpty($seen);
        foreach ($seen as $step) {
            $this->assertGreaterThanOrEqual(0.75, $step->renderScale);
            $this->assertNotSame(ShaderQuality::Unlit, $step->shaderQuality);
        }
        $last = $seen[array_key_last($seen)];
        $this->assertEqualsWithDelta(0.8, $last->renderScale, 1e-9, 'the cheapest allowed level above 0.75');
        // Everything else still went down: the search is not cut off at the first skipped step.
        $this->assertSame(1, $last->anisotropy);
    }

    public function testWithoutAFloorTheStackReachesUnlitAndHalfScale(): void
    {
        $s = new GraphicsSettings();
        $last = $s;
        for ($i = 0; $i < 200 && ($next = AdaptiveTierStack::downgrade($last)) !== null; $i++) {
            $last = $next;
        }
        $this->assertEqualsWithDelta(0.5, $last->renderScale, 1e-9);
        $this->assertSame(ShaderQuality::Unlit, $last->shaderQuality);
    }

    /** @return iterable<string, array{CalibrationFloor, list<ShaderQuality>}> */
    public static function shaderFloors(): iterable
    {
        yield 'no unlit, Lite follows' => [new CalibrationFloor(allowUnlit: false), []];
        yield 'no unlit, Lite allowed' => [new CalibrationFloor(allowUnlit: false, allowLite: true), [ShaderQuality::Lite]];
        yield 'no Lite' => [new CalibrationFloor(allowLite: false), [ShaderQuality::Unlit]];
        yield 'everything' => [new CalibrationFloor(), [ShaderQuality::Lite, ShaderQuality::Unlit]];
    }

    /** @param list<ShaderQuality> $expected the tiers below Full the stack passes through */
    #[\PHPUnit\Framework\Attributes\DataProvider('shaderFloors')]
    public function testTheFloorDecidesWhichShaderTiersTheStackMayReach(CalibrationFloor $floor, array $expected): void
    {
        $s = new GraphicsSettings();
        $seen = [];
        for ($i = 0; $i < 200 && ($s = AdaptiveTierStack::downgrade($s, $floor)) !== null; $i++) {
            if ($s->shaderQuality !== ShaderQuality::Full && !in_array($s->shaderQuality, $seen, true)) {
                $seen[] = $s->shaderQuality;
            }
        }

        $this->assertSame($expected, $seen);
    }

    public function testCalibrationRespectsTheConfiguredFloor(): void
    {
        $engine = $this->engine($this->config(floor: new CalibrationFloor(0.75, false)));
        $manager = new GraphicsSettingsManager($this->file(), new GraphicsSettings(targetFps: 240.0));
        $manager->bindEngine($engine);

        $result = $manager->recalibrate();

        $this->assertGreaterThanOrEqual(0.75, $result->finalSettings->renderScale);
        $this->assertSame(ShaderQuality::Full, $result->finalSettings->shaderQuality);
        $this->assertFalse($result->metTarget(), 'the synthetic machine cannot reach 240 fps above the floor');
    }

    public function testUserUpdatesAreNotClampedByTheFloor(): void
    {
        $engine = $this->engine($this->config(floor: new CalibrationFloor(0.75, false)));
        $engine->graphics->update(static fn(GraphicsSettings $s): GraphicsSettings => $s->with(renderScale: 0.5, shaderQuality: ShaderQuality::Unlit));

        $this->assertEqualsWithDelta(0.5, $engine->graphics->settings()->renderScale, 1e-9);
        $this->assertSame(ShaderQuality::Unlit, $engine->graphics->settings()->shaderQuality);
    }

    public function testBusyMachineDiscardsTheRunKeepsTheSettingsAndWritesTheFile(): void
    {
        $probe = $this->probe(0.9);
        $engine = $this->engine($this->config(targetFps: 240.0, probe: $probe));
        $manager = new GraphicsSettingsManager($this->file(), new GraphicsSettings(targetFps: 240.0));
        $manager->bindEngine($engine);
        $start = $manager->settings()->toJson();

        $result = $manager->recalibrate();

        $this->assertTrue($result->discardedForLoad);
        $this->assertSame([], $result->tierHistory, 'busy beforehand: no frames were spent');
        $this->assertFalse($result->metTarget());
        $this->assertSame($start, $manager->settings()->toJson());
        $this->assertFileExists($this->file());
        $saved = json_decode((string) file_get_contents($this->file()), true);
        $this->assertIsArray($saved);
        $this->assertSame(['status' => 'discarded', 'discarded' => 1], $saved['calibration']);

        // A discarded run is tried again at the next start ...
        $reloaded = new GraphicsSettingsManager($this->file());
        $this->assertTrue($reloaded->needsCalibration());
        $this->assertSame('discarded', $reloaded->calibrationStatus());
    }

    public function testLoadAppearingDuringTheMeasurementDiscardsIt(): void
    {
        $probe = new class implements SystemLoadProbe {
            private int $n = 0;

            public function settleSeconds(): float
            {
                return 0.0;
            }

            public function busy(): ?float
            {
                return $this->n++ === 0 ? 0.1 : 0.95; // quiet before, busy after
            }
        };
        $engine = $this->engine($this->config(probe: $probe));
        $manager = new GraphicsSettingsManager($this->file(), new GraphicsSettings(targetFps: 240.0));
        $manager->bindEngine($engine);
        $start = $manager->settings()->toJson();

        $result = $manager->recalibrate();

        $this->assertTrue($result->discardedForLoad);
        $this->assertNotEmpty($result->tierHistory, 'the frames were measured, then thrown away');
        $this->assertSame($start, $manager->settings()->toJson(), 'the tuner\'s preview tiers are gone again');
        $this->assertEqualsWithDelta(0.1, (float) $result->loadBefore, 1e-9);
        $this->assertEqualsWithDelta(0.95, (float) $result->loadAfter, 1e-9);
    }

    public function testTheTunerWaitsForTheProbeToSettleBeforeTheAfterRead(): void
    {
        $times = [];
        $probe = new class($times) implements SystemLoadProbe {
            /** @param list<float> $times */
            public function __construct(public array &$times) {}

            public function settleSeconds(): float
            {
                return 0.25;
            }

            public function busy(): ?float
            {
                $this->times[] = microtime(true);

                return 0.1;
            }
        };
        $engine = $this->engine($this->config(probe: $probe));
        $manager = new GraphicsSettingsManager($this->file(), new GraphicsSettings());
        $manager->bindEngine($engine);

        $manager->recalibrate();

        $this->assertCount(2, $times, 'a read before and one after');
        $this->assertGreaterThanOrEqual(0.24, $times[1] - $times[0], 'the after-read waited for the counters to settle');
    }

    public function testHostProbeSettlesForTheGpuSamplePeriod(): void
    {
        $this->assertGreaterThanOrEqual(1.0, (new HostLoadProbe())->settleSeconds());
    }

    public function testQuietMachineIsAcceptedAndStopsRetrying(): void
    {
        $engine = $this->engine($this->config(targetFps: 240.0, probe: $this->probe(0.2)));
        $manager = new GraphicsSettingsManager($this->file(), new GraphicsSettings(targetFps: 240.0));
        $manager->bindEngine($engine);

        $result = $manager->recalibrate();

        $this->assertFalse($result->discardedForLoad);
        $this->assertSame('ok', $manager->calibrationStatus());
        $this->assertFalse($manager->needsCalibration());
    }

    public function testDiscardedRunsStopAfterTheLimit(): void
    {
        $engine = $this->engine($this->config(probe: $this->probe(0.9)));
        $manager = new GraphicsSettingsManager($this->file(), new GraphicsSettings());
        $manager->bindEngine($engine);
        for ($i = 0; $i < GraphicsSettingsManager::MAX_DISCARDED_CALIBRATIONS; $i++) {
            $this->assertTrue($manager->needsCalibration(), "run {$i} is still due");
            $manager->recalibrate();
        }
        $this->assertFalse($manager->needsCalibration(), 'the engine stops asking after the limit');
    }

    public function testUnknownLoadTrustsTheMeasurement(): void
    {
        $engine = $this->engine($this->config(probe: $this->probe(null)));
        $manager = new GraphicsSettingsManager($this->file(), new GraphicsSettings());
        $manager->bindEngine($engine);

        $this->assertFalse($manager->recalibrate()->discardedForLoad);
    }

    public function testMaxLoadZeroDisablesTheCheck(): void
    {
        $probe = $this->probe(1.0);
        $engine = $this->engine(new EngineConfig(
            headless: true,
            skipSplash: true,
            graphicsSettingsPath: $this->file(),
            calibrationMaxLoad: 0.0,
            calibrationLoadProbe: $probe,
        ));
        $manager = new GraphicsSettingsManager($this->file(), new GraphicsSettings());
        $manager->bindEngine($engine);

        $this->assertFalse($manager->recalibrate()->discardedForLoad);
        $this->assertSame(0, $probe->calls);
    }

    public function testHeadlessEngineNeverCalibratesThroughTheEngine(): void
    {
        $engine = $this->engine($this->config(defer: true));
        $this->assertTrue($engine->graphics->needsCalibration(), 'no file yet');
        $this->assertFalse($engine->isCalibrationPending(), 'headless: nothing to measure');
        $this->assertFalse($engine->runPendingCalibration());
        $this->assertFileDoesNotExist($this->file());
    }

    public function testRelativeSettingsPathIsFixedAgainstTheWorkingDirectory(): void
    {
        $old = getcwd();
        chdir($this->dir);
        try {
            $manager = new GraphicsSettingsManager('rel/graphics.json');
            chdir(sys_get_temp_dir());
            $manager->save();
        } finally {
            chdir((string) $old);
        }

        $this->assertSame(realpath($this->dir) . DIRECTORY_SEPARATOR . 'rel' . DIRECTORY_SEPARATOR . 'graphics.json', realpath($manager->path()));
        $this->assertFileExists($this->dir . DIRECTORY_SEPARATOR . 'rel' . DIRECTORY_SEPARATOR . 'graphics.json');
        @unlink($this->dir . DIRECTORY_SEPARATOR . 'rel' . DIRECTORY_SEPARATOR . 'graphics.json');
        @rmdir($this->dir . DIRECTORY_SEPARATOR . 'rel');
    }

    public function testOffModeNeedsNoCalibrationEvenWithoutAFile(): void
    {
        $manager = new GraphicsSettingsManager($this->file(), new GraphicsSettings(mode: QualityMode::Off));
        $this->assertFalse($manager->needsCalibration());
        $this->assertTrue((new GraphicsSettingsManager($this->dir . DIRECTORY_SEPARATOR . 'other.json'))->needsCalibration());
    }

    public function testHostLoadProbeParsers(): void
    {
        $this->assertEqualsWithDelta(0.6, (float) HostLoadProbe::parsePercent("60\r\n"), 1e-9);
        $this->assertEqualsWithDelta(0.605, (float) HostLoadProbe::parsePercent('60,5'), 1e-9);
        $this->assertNull(HostLoadProbe::parsePercent(''));
        $this->assertNull(HostLoadProbe::parsePercent('N/A'));
        $this->assertSame(1.0, HostLoadProbe::parsePercent('250'));
        $this->assertEqualsWithDelta(0.9, (float) HostLoadProbe::parseGpuUtilisation("12\n90\n"), 1e-9);
        $this->assertNull(HostLoadProbe::parseGpuUtilisation("[N/A]\n"));
    }
}
