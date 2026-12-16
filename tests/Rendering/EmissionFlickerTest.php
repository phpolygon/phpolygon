<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Effects\EffectRegistry;
use PHPolygon\Rendering\Effects\FlashClass;
use PHPolygon\Rendering\Effects\ReducedMotion;
use PHPolygon\Rendering\EmissionFlicker;
use PHPolygon\Rendering\FlickerWaveform;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\ShaderPath;
use PHPUnit\Framework\TestCase;

final class EmissionFlickerTest extends TestCase
{
    public function testAMaterialNeedsItsShaderPathOnlyWithAFlickerAndKeepsItThroughOtherWithMethods(): void
    {
        $plain = new Material(albedo: new Color(0.1, 0.1, 0.1), emission: new Color(1.0, 0.8, 0.4));
        self::assertNull($plain->emissionFlicker);
        self::assertFalse(ShaderPath::EmissionFlicker->neededBy($plain));
        $flicker = new EmissionFlicker(2.0, 0.6);
        $lit = $plain->withEmissionFlicker($flicker);
        self::assertTrue(ShaderPath::EmissionFlicker->neededBy($lit));
        self::assertSame($flicker, $lit->withGrime(1.0)->emissionFlicker);
        self::assertNull($lit->withEmissionFlicker(null)->emissionFlicker);
    }

    public function testTheComfortOptionsWin(): void
    {
        $f = new EmissionFlicker(8.0, 0.9, FlickerWaveform::Square, 3.0, 1);
        [$u, $source] = $f->uniforms(false, false);
        self::assertSame([8.0, 0.9, 1.0, 3.0], $u);
        self::assertSame(2.0, $source, 'component y');
        [$u] = $f->uniforms(false, true);
        self::assertSame([EmissionFlicker::FLASH_SAFE_HZ, EmissionFlicker::FLASH_SAFE_DEPTH, 1.0, 3.0], $u);
        [$u] = $f->uniforms(true, false);
        self::assertSame(0.0, $u[1], 'reduced motion: steady and full');
        [$u] = (new EmissionFlicker(1.0, 0.2))->uniforms(false, true);
        self::assertSame(1.0, $u[0], 'a slow, gentle flicker is left as it is');
        self::assertSame(0.2, $u[1]);
    }

    public function testNonsenseIsRefused(): void
    {
        foreach ([
            static fn () => new EmissionFlicker(0.0),
            static fn () => new EmissionFlicker(1.0, 1.5),
            static fn () => new EmissionFlicker(1.0, phaseComponent: 3),
        ] as $make) {
            try {
                $make();
                self::fail('expected an InvalidArgumentException');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testTheRegisterEntrySaysItFlashesAndGoesOffUnderReducedMotion(): void
    {
        EmissionFlicker::register();
        $entry = EffectRegistry::get(EmissionFlicker::EFFECT);
        self::assertNotNull($entry);
        self::assertSame(FlashClass::Flashing, $entry->flash);
        self::assertSame(ReducedMotion::Off, $entry->reducedMotion);
    }

    public function testTheShaderHasTheGuardedBlock(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/resources/shaders/source/vio/mesh3d.frag.glsl');
        self::assertSame(2, substr_count($source, '#ifndef PHPOLYGON_OMIT_EMISSION_FLICKER'));
        self::assertSame(2, substr_count($source, '#endif // PHPOLYGON_OMIT_EMISSION_FLICKER'));
    }
}
