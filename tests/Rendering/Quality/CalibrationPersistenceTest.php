<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering\Quality;

use PHPolygon\Engine;
use PHPolygon\EngineConfig;
use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\GraphicsSettingsManager;
use PHPUnit\Framework\TestCase;

/** The first-launch calibration writes graphics.json whatever it decides (6a of the hook round). */
final class CalibrationPersistenceTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'phpolygon_calib_' . uniqid();
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    private function engine(string $file): Engine
    {
        return new Engine(new EngineConfig(headless: true, skipSplash: true, firstLaunchCalibration: false, graphicsSettingsPath: $file));
    }

    /** A target so low that the first tier (the defaults) already meets it: nothing changes during the search. */
    public function testRecalibrationPersistsWhenTheFirstTierMeetsTheTarget(): void
    {
        $file = $this->dir . DIRECTORY_SEPARATOR . 'graphics.json';
        $engine = $this->engine($file);
        $manager = new GraphicsSettingsManager($file, new GraphicsSettings(targetFps: 15.0));
        $manager->bindEngine($engine);
        $this->assertFileDoesNotExist($file);

        $result = $manager->recalibrate();

        $this->assertCount(1, $result->tierHistory, 'the defaults met the target: one tier');
        $this->assertFileExists($file, 'the calibration must persist even when no setting changed');
        $saved = json_decode((string) file_get_contents($file), true);
        $this->assertIsArray($saved);
        $this->assertSame($manager->hardwareFingerprint(), $saved['hardwareFingerprint']);
    }

    public function testRecalibrationPersistsWhenTheTunerStepsDown(): void
    {
        $file = $this->dir . DIRECTORY_SEPARATOR . 'graphics.json';
        $engine = $this->engine($file);
        $manager = new GraphicsSettingsManager($file, new GraphicsSettings(targetFps: 240.0));
        $manager->bindEngine($engine);

        $result = $manager->recalibrate();

        $this->assertGreaterThan(1, count($result->tierHistory));
        $this->assertFileExists($file);
        $reloaded = new GraphicsSettingsManager($file);
        $this->assertSame($result->finalSettings->toJson(), $reloaded->settings()->toJson());
    }
}
