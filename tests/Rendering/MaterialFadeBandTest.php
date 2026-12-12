<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\VioRenderer3D;

/** The data side of Material::withFadeBand(); the pixels are VioFadeBandTest's. */
final class MaterialFadeBandTest extends TestCase
{
    public function testTheBandIsTheFadeInPlusASecondRange(): void
    {
        $base = new Material(albedo: new Color(0.2, 0.5, 0.1), roughness: 0.7);
        $band = $base->withFadeBand(10.0, 15.0, 40.0, 50.0);

        self::assertSame($base->withFadeInDistance(10.0, 15.0)->fadeDistance, $band->fadeDistance);
        self::assertSame([40.0, 50.0], $band->fadeFarDistance);
        self::assertSame(0.7, $band->roughness);
        self::assertSame([0.0, 0.0], $base->fadeFarDistance);
        self::assertTrue(VioRenderer3D::needsCutout($band));
    }

    public function testAnotherDerivationKeepsTheBand(): void
    {
        $band = (new Material())->withFadeBand(10.0, 15.0, 40.0, 50.0);

        foreach ([$band->withEmission(new Color(1.0, 0.0, 0.0)), $band->withWetness(0.5), $band->withTextureFilter(mipBias: -0.5)] as $derived) {
            self::assertSame($band->fadeDistance, $derived->fadeDistance);
            self::assertSame([40.0, 50.0], $derived->fadeFarDistance);
        }
    }

    public function testASingleRangeReplacesTheWholeBand(): void
    {
        $band = (new Material())->withFadeBand(10.0, 15.0, 40.0, 50.0);

        self::assertSame([0.0, 0.0], $band->withFadeDistance(1.0, 2.0)->fadeFarDistance);
        self::assertSame([0.0, 0.0], $band->withFadeInDistance(1.0, 2.0)->fadeFarDistance);
        self::assertSame([0.0, 0.0], $band->withFadeDistance(0.0, 0.0)->fadeDistance);
    }

    public function testOverlappingRangesAreAllowed(): void
    {
        self::assertSame([12.0, 30.0], (new Material())->withFadeBand(10.0, 20.0, 12.0, 30.0)->fadeFarDistance);
    }

    /** @return iterable<string, array{float, float, float, float}> */
    public static function badBands(): iterable
    {
        yield 'negative start' => [-1.0, 5.0, 10.0, 20.0];
        yield 'empty fade-in' => [5.0, 5.0, 10.0, 20.0];
        yield 'reversed fade-in' => [8.0, 5.0, 10.0, 20.0];
        yield 'empty fade-out' => [1.0, 5.0, 10.0, 10.0];
        yield 'reversed fade-out' => [1.0, 5.0, 20.0, 10.0];
        yield 'fade-out starts before the fade-in' => [5.0, 10.0, 4.0, 20.0];
        yield 'fade-out ends before the fade-in' => [5.0, 10.0, 6.0, 9.0];
    }

    #[DataProvider('badBands')]
    public function testARangeThatCannotFitItsNeighboursIsRefused(float $inStart, float $inEnd, float $outStart, float $outEnd): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Material())->withFadeBand($inStart, $inEnd, $outStart, $outEnd);
    }
}
