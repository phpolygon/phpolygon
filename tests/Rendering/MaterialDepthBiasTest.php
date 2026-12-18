<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\TestCase;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Material;

/** The data side of Material::$depthBias; the pixels are VioDepthBiasTest's. */
final class MaterialDepthBiasTest extends TestCase
{
    public function testItDefaultsToNoOffset(): void
    {
        self::assertSame(0.0, (new Material())->depthBias);
    }

    public function testWithDepthBiasKeepsTheRestOfTheMaterial(): void
    {
        $base = new Material(albedo: new Color(0.2, 0.5, 0.1), roughness: 0.7);
        $decal = $base->withDepthBias(-4.0);

        self::assertSame(-4.0, $decal->depthBias);
        self::assertSame(0.7, $decal->roughness);
        self::assertSame(0.0, $base->depthBias);
    }

    public function testAnotherDerivationKeepsTheOffset(): void
    {
        $decal = (new Material())->withDepthBias(-3.0);

        foreach ([$decal->withEmission(new Color(1.0, 0.0, 0.0)), $decal->withWetness(0.5), $decal->withTextureFilter(mipBias: -0.5)] as $derived) {
            self::assertSame(-3.0, $derived->depthBias);
        }
    }

    public function testTheOffsetIsClamped(): void
    {
        self::assertSame(-64.0, (new Material())->withDepthBias(-1000.0)->depthBias);
        self::assertSame(64.0, (new Material())->withDepthBias(1000.0)->depthBias);
    }
}
