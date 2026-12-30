<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\TestCase;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\SetSky;
use PHPolygon\Rendering\VioEnvironmentCubemap;

/** The star shape of SetSky: its defaults are today's look, and a change redraws the sky cube. */
final class SkyStarShapeTest extends TestCase
{
    public function testTheDefaultsAreTheOldLook(): void
    {
        $sky = self::sky();

        self::assertSame([1.0, 1.0, 0.0], [$sky->starSize, $sky->starDensity, $sky->starVariation]);
    }

    public function testEveryShapeValueIsPartOfTheSkyHash(): void
    {
        $base = VioEnvironmentCubemap::skyHash(self::sky());

        self::assertNotSame($base, VioEnvironmentCubemap::skyHash(self::sky(size: 0.5)));
        self::assertNotSame($base, VioEnvironmentCubemap::skyHash(self::sky(density: 0.5)));
        self::assertNotSame($base, VioEnvironmentCubemap::skyHash(self::sky(variation: 0.5)));
    }

    private static function sky(float $size = 1.0, float $density = 1.0, float $variation = 0.0): SetSky
    {
        $black = Color::black();

        return new SetSky(
            new Vec3(0.0, -1.0, 0.0), $black, 0.0, $black, $black, $black,
            starBrightness: 0.7, starSize: $size, starDensity: $density, starVariation: $variation,
        );
    }
}
