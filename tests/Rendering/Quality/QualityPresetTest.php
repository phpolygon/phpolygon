<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering\Quality;

use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\Quality\ColorGradingPreset;
use PHPolygon\Rendering\Quality\QualityMode;
use PHPolygon\Rendering\Quality\QualityPreset;
use PHPolygon\Rendering\Quality\ShadowQuality;
use PHPUnit\Framework\TestCase;

final class QualityPresetTest extends TestCase
{
    public function testMediumIsTheEngineDefault(): void
    {
        $defaults = new GraphicsSettings();

        self::assertSame($defaults->toJson(), QualityPreset::Medium->applyTo($defaults)->toJson());
        self::assertSame(QualityPreset::Medium, QualityPreset::matching($defaults));
    }

    public function testEveryPresetIsRecognisedAgain(): void
    {
        foreach (QualityPreset::cases() as $preset) {
            self::assertSame($preset, QualityPreset::matching($preset->applyTo(new GraphicsSettings())));
        }
    }

    public function testAHandPickedMixMatchesNone(): void
    {
        $mixed = QualityPreset::High->applyTo(new GraphicsSettings())->with(shadowQuality: ShadowQuality::Off);

        self::assertNull(QualityPreset::matching($mixed));
    }

    public function testPlayerChoicesOutsideTheTiersSurvive(): void
    {
        $player = (new GraphicsSettings())->with(
            mode: QualityMode::Off,
            renderScale: 0.75,
            vsync: false,
            fpsCap: 60,
            colorGrading: ColorGradingPreset::Warm,
        );
        $low = QualityPreset::Low->applyTo($player);

        self::assertSame(QualityMode::Off, $low->mode);
        self::assertSame(0.75, $low->renderScale);
        self::assertFalse($low->vsync);
        self::assertSame(60, $low->fpsCap);
        self::assertSame(ColorGradingPreset::Warm, $low->colorGrading);
        self::assertSame(ShadowQuality::Low, $low->shadowQuality);
    }
}
