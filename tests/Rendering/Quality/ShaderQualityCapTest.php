<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering\Quality;

use PHPUnit\Framework\TestCase;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\GpuClass;
use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\GraphicsSettingsManager;
use PHPolygon\Rendering\Quality\AdaptiveTierStack;
use PHPolygon\Rendering\Quality\ShaderQuality;
use PHPolygon\Rendering\Quality\SurfaceRelief;
use PHPolygon\Rendering\Quality\TourBenchmark;
use PHPolygon\Rendering\Quality\TourStation;

/** A GPU that cannot take a shader tier: no path through the manager may hand it to the renderer. */
final class ShaderQualityCapTest extends TestCase
{
    private const array WEAK = ['name' => 'Intel(R) UHD Graphics 630', 'type' => 'integrated', 'vendorId' => 0x8086];
    private const array STRONG = ['name' => 'NVIDIA GeForce RTX 2080', 'type' => 'discrete', 'vendorId' => 0x10DE];

    private string $path;

    protected function setUp(): void
    {
        AdaptiveTierStack::clearSteps();
        $this->path = sys_get_temp_dir() . '/phpolygon-cap-' . bin2hex(random_bytes(6)) . '.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    /** @param array{name: string, type: string, vendorId: int} $adapter */
    private function cap(GraphicsSettingsManager $manager, array $adapter = self::WEAK): bool
    {
        return $manager->capShaderQuality(ShaderQuality::Lite, GpuClass::intelEntryLevelIntegrated(), $adapter);
    }

    private static function choose(GraphicsSettingsManager $manager, ShaderQuality $tier): void
    {
        $manager->update(static fn (GraphicsSettings $s): GraphicsSettings => $s->with(shaderQuality: $tier));
    }

    public function testAStoredHigherTierIsLoweredAndRewritten(): void
    {
        (new GraphicsSettingsManager($this->path))->save();
        $manager = new GraphicsSettingsManager($this->path);

        self::assertTrue($this->cap($manager));
        self::assertSame(ShaderQuality::Lite, $manager->settings()->shaderQuality);
        self::assertSame(ShaderQuality::Lite, $manager->maxShaderQuality());
        self::assertSame(ShaderQuality::Lite, (new GraphicsSettingsManager($this->path))->settings()->shaderQuality);
    }

    public function testNoUpdateOrPreviewGoesAboveTheCap(): void
    {
        $manager = new GraphicsSettingsManager($this->path);
        $this->cap($manager);

        self::choose($manager, ShaderQuality::Full);
        self::assertSame(ShaderQuality::Lite, $manager->settings()->shaderQuality);

        $manager->previewSettings((new GraphicsSettings())->with(shaderQuality: ShaderQuality::Full));
        self::assertSame(ShaderQuality::Lite, $manager->settings()->shaderQuality);

        self::choose($manager, ShaderQuality::Unlit);
        self::assertSame(ShaderQuality::Unlit, $manager->settings()->shaderQuality);
    }

    public function testTheCapAloneWritesNoFile(): void
    {
        $this->cap(new GraphicsSettingsManager($this->path));

        self::assertFileDoesNotExist($this->path);
    }

    public function testAnotherGpuIsNotCapped(): void
    {
        $manager = new GraphicsSettingsManager($this->path);

        self::assertFalse($this->cap($manager, self::STRONG));
        self::choose($manager, ShaderQuality::Unlit);
        self::choose($manager, ShaderQuality::Full);
        self::assertSame(ShaderQuality::Full, $manager->settings()->shaderQuality);
        self::assertSame(ShaderQuality::Full, $manager->maxShaderQuality());
    }

    public function testTheAdaptiveStackStepsPastACappedTier(): void
    {
        $current = (new GraphicsSettings())->with(shaderQuality: ShaderQuality::Lite, surfaceRelief: SurfaceRelief::Off, anisotropy: 16);

        self::assertSame(ShaderQuality::Full, AdaptiveTierStack::upgrade($current)?->shaderQuality);
        $next = AdaptiveTierStack::upgrade($current, ShaderQuality::Lite);
        self::assertNotNull($next);
        self::assertSame(ShaderQuality::Lite, $next->shaderQuality);
        self::assertNotEquals($current->toJson(), $next->toJson());
    }

    public function testTheTourBenchmarkNeverProposesACappedTier(): void
    {
        $start = (new GraphicsSettings())->with(shaderQuality: ShaderQuality::Lite, surfaceRelief: SurfaceRelief::Off);
        $benchmark = new TourBenchmark(
            [new TourStation('a', new Vec3(0, 2, 0), new Vec3(1, 2, 0))],
            60.0,
            $start,
            maxShaderQuality: ShaderQuality::Lite,
        );

        for ($i = 0; $i < 10_000 && !$benchmark->done(); $i++) {
            $benchmark->frame(1.0, 1.0 / 60.0);
            self::assertSame(ShaderQuality::Lite, $benchmark->settings()->shaderQuality);
        }
        self::assertTrue($benchmark->done());
    }
}
