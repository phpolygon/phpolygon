<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\SetSky;
use PHPolygon\Rendering\VioEnvironmentCubemap;
use PHPUnit\Framework\TestCase;

/** SetSky's city glow: off by default, part of the sky hash so the environment cube follows it. */
final class SkyCityGlowTest extends TestCase
{
    private function sky(float $glow = 0.0, ?Color $color = null, float $height = 0.25): SetSky
    {
        $args = [
            new Vec3(0.0, 1.0, 0.0), new Color(1.0, 1.0, 1.0), 1.0,
            new Color(0.2, 0.3, 0.8), new Color(0.7, 0.8, 0.9), new Color(0.3, 0.3, 0.3),
        ];
        if ($color === null) {
            return new SetSky(...$args, cityGlowIntensity: $glow, cityGlowHeight: $height);
        }

        return new SetSky(...$args, cityGlowColor: $color, cityGlowIntensity: $glow, cityGlowHeight: $height);
    }

    public function testGlowIsOffByDefault(): void
    {
        $sky = new SetSky(new Vec3(0.0, 1.0, 0.0), new Color(1.0, 1.0, 1.0), 1.0, new Color(0.2, 0.3, 0.8), new Color(0.7, 0.8, 0.9), new Color(0.3, 0.3, 0.3));

        $this->assertSame(0.0, $sky->cityGlowIntensity);
        $this->assertSame(0.25, $sky->cityGlowHeight);
    }

    public function testGlowChangesTheSkyHash(): void
    {
        $off = VioEnvironmentCubemap::skyHash($this->sky());
        $this->assertSame($off, VioEnvironmentCubemap::skyHash($this->sky()), 'stable');
        $this->assertNotSame($off, VioEnvironmentCubemap::skyHash($this->sky(0.5)));
        $this->assertNotSame(VioEnvironmentCubemap::skyHash($this->sky(0.5)), VioEnvironmentCubemap::skyHash($this->sky(0.5, new Color(0.2, 0.9, 0.4))));
        $this->assertNotSame(VioEnvironmentCubemap::skyHash($this->sky(0.5)), VioEnvironmentCubemap::skyHash($this->sky(0.5, null, 0.1)));
    }

    public function testGlowColourWithZeroIntensityIsStillTheOffSky(): void
    {
        $this->assertSame(
            VioEnvironmentCubemap::skyHash($this->sky(0.0)),
            VioEnvironmentCubemap::skyHash($this->sky(0.0, new Color(0.0, 1.0, 0.0))),
        );
    }
}
