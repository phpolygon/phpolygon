<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\TestCase;
use PHPolygon\Rendering\GpuClass;
use PHPolygon\Rendering\GraphicsSettingsManager;
use PHPolygon\Rendering\Quality\ShaderQuality;

final class FirstRunShaderQualityTest extends TestCase
{
    private const WEAK = ['name' => 'Intel(R) UHD Graphics 630', 'vendorId' => 0x8086, 'type' => 'integrated'];
    private const STRONG = ['name' => 'NVIDIA GeForce RTX 2080', 'vendorId' => 0x10DE, 'type' => 'discrete'];

    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/phpolygon-firstrun-' . bin2hex(random_bytes(6)) . '.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    public function testAMatchingGpuStartsInTheGivenTierAndKeepsIt(): void
    {
        $manager = new GraphicsSettingsManager($this->path);

        self::assertTrue($manager->applyFirstRunShaderQuality(ShaderQuality::Lite, GpuClass::intelEntryLevelIntegrated(), self::WEAK));
        self::assertSame(ShaderQuality::Lite, $manager->settings()->shaderQuality);
        self::assertSame(ShaderQuality::Lite, (new GraphicsSettingsManager($this->path))->settings()->shaderQuality);
    }

    public function testAnotherGpuIsLeftAlone(): void
    {
        $manager = new GraphicsSettingsManager($this->path);

        self::assertFalse($manager->applyFirstRunShaderQuality(ShaderQuality::Lite, GpuClass::intelEntryLevelIntegrated(), self::STRONG));
        self::assertSame(ShaderQuality::Full, $manager->settings()->shaderQuality);
        self::assertFileDoesNotExist($this->path);
    }

    public function testSavedSettingsAreNeverOverridden(): void
    {
        (new GraphicsSettingsManager($this->path))->save();
        $manager = new GraphicsSettingsManager($this->path);

        self::assertTrue($manager->hasStoredSettings());
        self::assertFalse($manager->applyFirstRunShaderQuality(ShaderQuality::Lite, GpuClass::intelEntryLevelIntegrated(), self::WEAK));
        self::assertSame(ShaderQuality::Full, $manager->settings()->shaderQuality);
    }

    public function testSettingsWrittenDuringThisRunStillCountAsFirstRun(): void
    {
        $manager = new GraphicsSettingsManager($this->path);
        $manager->save();

        self::assertFalse($manager->hasStoredSettings());
        self::assertTrue($manager->applyFirstRunShaderQuality(ShaderQuality::Lite, GpuClass::intelEntryLevelIntegrated(), self::WEAK));
    }

    public function testWithoutANamedAdapterNothingChanges(): void
    {
        $manager = new GraphicsSettingsManager($this->path);

        self::assertFalse($manager->applyFirstRunShaderQuality(ShaderQuality::Lite, GpuClass::intelEntryLevelIntegrated()));
        self::assertSame(ShaderQuality::Full, $manager->settings()->shaderQuality);
    }
}
