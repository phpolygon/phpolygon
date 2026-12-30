<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\TestCase;
use PHPolygon\Rendering\GpuClass;
use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\GraphicsSettingsManager;
use PHPolygon\Rendering\Quality\ShaderQuality;

final class ShaderQualityMigrationTest extends TestCase
{
    private const WEAK = ['name' => 'Intel(R) UHD Graphics 630', 'vendorId' => 0x8086, 'type' => 'integrated'];
    private const STRONG = ['name' => 'NVIDIA GeForce RTX 2080', 'vendorId' => 0x10DE, 'type' => 'discrete'];
    private const ID = 'full-to-lite';

    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/phpolygon-tiermigration-' . bin2hex(random_bytes(6)) . '.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    public function testSavedFullOnAMatchingGpuIsSwitchedOnce(): void
    {
        $this->store(ShaderQuality::Full);

        $manager = new GraphicsSettingsManager($this->path);
        self::assertTrue($this->migrate($manager, self::WEAK));
        self::assertSame(ShaderQuality::Lite, (new GraphicsSettingsManager($this->path))->settings()->shaderQuality);
    }

    public function testALaterChoiceOfTheOldTierStays(): void
    {
        $this->store(ShaderQuality::Full);
        $this->migrate(new GraphicsSettingsManager($this->path), self::WEAK);
        $this->choose(ShaderQuality::Full);

        $manager = new GraphicsSettingsManager($this->path);
        self::assertFalse($this->migrate($manager, self::WEAK));
        self::assertSame(ShaderQuality::Full, $manager->settings()->shaderQuality);
    }

    public function testAnotherSavedTierIsKeptAndTheMigrationIsSpent(): void
    {
        $this->store(ShaderQuality::Unlit);

        $manager = new GraphicsSettingsManager($this->path);
        self::assertFalse($this->migrate($manager, self::WEAK));
        self::assertSame(ShaderQuality::Unlit, $manager->settings()->shaderQuality);

        $this->choose(ShaderQuality::Full);
        self::assertFalse($this->migrate(new GraphicsSettingsManager($this->path), self::WEAK));
    }

    public function testAnotherGpuIsLeftAloneAndTheMigrationStaysOpen(): void
    {
        $this->store(ShaderQuality::Full);
        $before = file_get_contents($this->path);

        $manager = new GraphicsSettingsManager($this->path);
        self::assertFalse($this->migrate($manager, self::STRONG));
        self::assertSame($before, file_get_contents($this->path));
        self::assertTrue($this->migrate(new GraphicsSettingsManager($this->path), self::WEAK));
    }

    public function testWithoutANamedAdapterNothingChanges(): void
    {
        $this->store(ShaderQuality::Full);

        $manager = new GraphicsSettingsManager($this->path);
        self::assertFalse($this->migrate($manager, null));
        self::assertTrue($this->migrate(new GraphicsSettingsManager($this->path), self::WEAK));
    }

    public function testAFirstRunIsMarkedWithoutWritingAFileOfItsOwn(): void
    {
        $manager = new GraphicsSettingsManager($this->path);

        self::assertFalse($this->migrate($manager, self::WEAK));
        self::assertFileDoesNotExist($this->path);

        // Whatever is saved later in the run carries the marker.
        $manager->save();
        self::assertFalse($this->migrate(new GraphicsSettingsManager($this->path), self::WEAK));
    }

    public function testAFirstRunThatAlreadySavedIsMarkedInTheFile(): void
    {
        $manager = new GraphicsSettingsManager($this->path);
        $manager->save();

        self::assertFalse($this->migrate($manager, self::STRONG));
        self::assertFalse($this->migrate(new GraphicsSettingsManager($this->path), self::WEAK));
    }

    public function testTheMarkerSurvivesLaterSaves(): void
    {
        $this->store(ShaderQuality::Full);
        $this->migrate(new GraphicsSettingsManager($this->path), self::WEAK);

        $manager = new GraphicsSettingsManager($this->path);
        $manager->update(static fn (GraphicsSettings $s): GraphicsSettings => $s->with(bloom: !$s->bloom));
        $this->choose(ShaderQuality::Full);

        self::assertFalse($this->migrate(new GraphicsSettingsManager($this->path), self::WEAK));
    }

    public function testMigrationsAreIndependentById(): void
    {
        $this->store(ShaderQuality::Full);
        $this->migrate(new GraphicsSettingsManager($this->path), self::WEAK);
        $this->choose(ShaderQuality::Full);

        $manager = new GraphicsSettingsManager($this->path);
        self::assertTrue($manager->migrateShaderQuality('another', ShaderQuality::Full, ShaderQuality::Lite, GpuClass::intelEntryLevelIntegrated(), self::WEAK));
    }

    /** A settings file as an earlier version left it: no migration marker. */
    private function store(ShaderQuality $tier): void
    {
        file_put_contents($this->path, json_encode([
            'version' => 1,
            'settings' => (new GraphicsSettings())->with(shaderQuality: $tier)->toJson(),
        ], JSON_THROW_ON_ERROR));
    }

    private function choose(ShaderQuality $tier): void
    {
        (new GraphicsSettingsManager($this->path))->update(static fn (GraphicsSettings $s): GraphicsSettings => $s->with(shaderQuality: $tier));
    }

    /** @param array{name: string, type: string, vendorId: int}|null $adapter */
    private function migrate(GraphicsSettingsManager $manager, ?array $adapter): bool
    {
        return $manager->migrateShaderQuality(self::ID, ShaderQuality::Full, ShaderQuality::Lite, GpuClass::intelEntryLevelIntegrated(), $adapter);
    }
}
