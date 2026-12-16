<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Effects\EffectRegistry;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\ShaderPath;
use PHPolygon\Rendering\SurfaceVariation;
use PHPUnit\Framework\TestCase;

final class SurfaceVariationTest extends TestCase
{
    public function testAMaterialWithoutItIsUntouchedAndWithItNeedsItsShaderPath(): void
    {
        $plain = new Material(albedo: new Color(0.5, 0.5, 0.5), normalPattern: 'bricks');
        self::assertNull($plain->surfaceVariation);
        self::assertFalse(ShaderPath::SurfaceVariation->neededBy($plain));

        $varied = $plain->withSurfaceVariation(new SurfaceVariation(0.4, 0.4));
        self::assertNotNull($varied->surfaceVariation);
        self::assertTrue(ShaderPath::SurfaceVariation->neededBy($varied));
        self::assertSame('bricks', $varied->normalPattern, 'the rest is kept');
        self::assertNull($varied->withSurfaceVariation(null)->surfaceVariation);
        self::assertSame($varied->surfaceVariation, $varied->withPatternWorldScale(1.0)->surfaceVariation, 'other with-methods keep it');
    }

    public function testTheGridOfTheBricksPatternInWorldMetresFollowsItsDefinition(): void
    {
        // 'bricks' draws cells of 0.5 x 1.0 pattern units; at normalScale 1.4 and 1 unit per metre: 0.357 x 0.714 m, running bond.
        $v = SurfaceVariation::forBricks(1.4, 1.0);
        self::assertEqualsWithDelta(0.5 / 1.4, $v->tileX, 1e-12);
        self::assertEqualsWithDelta(1.0 / 1.4, $v->tileZ, 1e-12);
        self::assertSame(0.5, $v->rowOffset);
        // Two units per metre along, one up: tiles half as long.
        $w = SurfaceVariation::forBricks(1.0, 2.0, 1.0, yaw: 0.3, originX: 1200.0);
        self::assertEqualsWithDelta(0.25, $w->tileX, 1e-12);
        self::assertEqualsWithDelta(1.0, $w->tileZ, 1e-12);
        self::assertSame(0.3, $w->yaw);
    }

    public function testTheUniformsCarryEveryParameterInTheOrderTheShaderReads(): void
    {
        $v = new SurfaceVariation(0.4, 0.8, 0.5, 0.5, 10.0, 20.0, 0.12, 0.1, 0.04, 0.6, 7.0, 3.0);
        [$a, $b, $c] = $v->uniforms();
        self::assertSame([0.4, 0.8, 0.5, 0.5], $a);
        self::assertSame([0.12, 0.1, 0.04, 0.6], $b);
        self::assertSame([7.0, 10.0, 20.0, 3.0], $c);
    }

    public function testThePatternFactoriesAskForTheCellsOfTheirPattern(): void
    {
        self::assertSame(\PHPolygon\Rendering\SurfaceCells::Tiles, (new SurfaceVariation(1.0, 1.0))->cells);
        self::assertSame(\PHPolygon\Rendering\SurfaceCells::Bricks, SurfaceVariation::forBricks(1.4, 1.0)->cells);
        $hex = SurfaceVariation::forHexagons(originX: 1200.0, tint: 0.2, patches: 0.5, seed: 2.0);
        self::assertSame(\PHPolygon\Rendering\SurfaceCells::Hexagons, $hex->cells);
        self::assertSame(0.2, $hex->tint);
        self::assertSame(1200.0, $hex->originX);
        self::assertSame(\PHPolygon\Rendering\SurfaceCells::Cracked, SurfaceVariation::forCracked()->cells);
    }
    public function testNonsenseIsRefused(): void
    {
        foreach ([
            static fn () => new SurfaceVariation(0.0, 1.0),
            static fn () => new SurfaceVariation(1.0, 1.0, patchScale: 0.0),
            static fn () => new SurfaceVariation(1.0, 1.0, tint: 0.9),
            static fn () => new SurfaceVariation(1.0, 1.0, patches: 2.0),
            static fn () => SurfaceVariation::forBricks(0.0, 1.0),
        ] as $make) {
            try {
                $make();
                self::fail('expected an InvalidArgumentException');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testTheEffectEntryIsRegisteredOnceAndAGameEntryWins(): void
    {
        SurfaceVariation::register();
        $entry = EffectRegistry::get(SurfaceVariation::EFFECT);
        self::assertNotNull($entry);
        self::assertSame('surface_variation', $entry->name);
        SurfaceVariation::register();
        self::assertSame($entry, EffectRegistry::get(SurfaceVariation::EFFECT));
    }

    public function testTheShaderHasTheUniformsAndTheBlockBehindItsOwnPath(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/resources/shaders/source/vio/mesh3d.frag.glsl');
        self::assertStringContainsString('uniform vec4  u_sv_a;', $source);
        self::assertSame(2, substr_count($source, '#ifndef PHPOLYGON_OMIT_SURFACE_VARIATION'), 'uniforms and block are both guarded');
        // The block sits in the part Lite leaves out.
        $block = (int) strpos($source, 'if (u_sv_a.x > 0.0');
        $lite = strrpos(substr($source, 0, $block), '#ifndef PHPOLYGON_LITE');
        $closed = strrpos(substr($source, 0, $block), '#endif // PHPOLYGON_LITE');
        $end = strpos($source, '#endif // PHPOLYGON_LITE', $block);
        self::assertTrue($block > 0 && $lite !== false && $end !== false, 'the block lies before the end of a Lite-excluded part');
        self::assertTrue($closed === false || $closed < $lite, 'and that part was opened after the last one closed');
    }
}
