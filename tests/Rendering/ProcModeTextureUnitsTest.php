<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPolygon\Rendering\ProcModeShaderRegistry;
use PHPUnit\Framework\TestCase;

/** The snippet sampler budget follows the context's texture units (php-vio vio_texture_units). */
final class ProcModeTextureUnitsTest extends TestCase
{
    protected function tearDown(): void
    {
        ProcModeShaderRegistry::setTextureUnits(null);
    }

    public function testUnknownUnitsKeepTheVersionBasedBudget(): void
    {
        ProcModeShaderRegistry::setTextureUnits(null);

        self::assertNull(ProcModeShaderRegistry::textureUnits());
        self::assertSame(ProcModeShaderRegistry::MAX_SAMPLERS, ProcModeShaderRegistry::maxSamplers());
    }

    public function testSixteenUnitsMatchTheFormerTwelvePlusFourSplit(): void
    {
        ProcModeShaderRegistry::setTextureUnits(16);

        self::assertSame(ProcModeShaderRegistry::SAMPLER_REGISTERS_2_40, ProcModeShaderRegistry::samplerRegisters());
        self::assertSame(4, ProcModeShaderRegistry::maxSamplers());
    }

    public function testMoreUnitsGiveSnippetsMoreSamplers(): void
    {
        ProcModeShaderRegistry::setTextureUnits(768);

        self::assertSame(768 - ProcModeShaderRegistry::COMPARISON_SAMPLERS, ProcModeShaderRegistry::samplerRegisters());
        // All units above the engine's, less the normal map's slot that snippets skip.
        self::assertSame(768 - ProcModeShaderRegistry::FIRST_SAMPLER_SLOT - 4, ProcModeShaderRegistry::maxSamplers());
        self::assertTrue(ProcModeShaderRegistry::pointShadowAvailable());
    }

    public function testSamplersDeclaredBeforeTheContextMoveOffTheNormalMapSlotWhenUnitsArrive(): void
    {
        ProcModeShaderRegistry::clear();
        ProcModeShaderRegistry::setTextureUnits(null);
        foreach (['u_a', 'u_b', 'u_c', 'u_d'] as $name) {
            ProcModeShaderRegistry::declareSampler($name);
        }
        try {
            self::assertSame(ProcModeShaderRegistry::NORMAL_MAP_SLOT, ProcModeShaderRegistry::samplers()['u_d']);

            ProcModeShaderRegistry::setTextureUnits(768);
            self::assertSame([12, 13, 14, 19], array_values(ProcModeShaderRegistry::samplers()), 'not 15 to 18: normal map, scene copy, VAT, ocean');
            self::assertTrue(ProcModeShaderRegistry::normalMapAvailable(), 'its slot is free');

            ProcModeShaderRegistry::setTextureUnits(16);
            self::assertSame([12, 13, 14, 15], array_values(ProcModeShaderRegistry::samplers()));
            self::assertFalse(ProcModeShaderRegistry::normalMapAvailable(), 'the fourth sampler holds it');
        } finally {
            ProcModeShaderRegistry::clear();
        }
    }

    public function testNonPositiveUnitsAreIgnored(): void
    {
        ProcModeShaderRegistry::setTextureUnits(0);

        self::assertNull(ProcModeShaderRegistry::textureUnits());
    }
}
