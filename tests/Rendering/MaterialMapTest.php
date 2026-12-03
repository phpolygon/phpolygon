<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\TestCase;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialMap;
use PHPolygon\Rendering\ProcModeShaderRegistry;

/**
 * The optional material maps without a GPU: the Material fields survive every copy, and the maps
 * share the texture units and sampler registers with the snippet samplers.
 */
final class MaterialMapTest extends TestCase
{
    protected function setUp(): void
    {
        ProcModeShaderRegistry::clear();
    }

    protected function tearDown(): void
    {
        ProcModeShaderRegistry::setTextureUnits(null);
        ProcModeShaderRegistry::clear();
    }

    public function testAMaterialHasNoMapsByDefault(): void
    {
        $material = new Material();
        foreach (MaterialMap::cases() as $map) {
            self::assertNull($map->textureOf($material));
        }
        self::assertSame(1.0, $material->occlusionStrength);
        self::assertSame(8.0, $material->detailNormalScale);
        self::assertSame(1.0, $material->detailNormalIntensity);
    }

    public function testTheMapsSurviveEveryCopy(): void
    {
        $material = (new Material())
            ->withOrmTexture('orm', 0.5)
            ->withEmissionTexture('glow', new Color(2.0, 2.0, 2.0))
            ->withDetailNormal('grain', 12.0, 0.75);

        // One with*() of each kind: the field list of copy() and derive() on top of it.
        foreach ([$material->withReactive(0.5), $material->withWeathering(0.0), $material->withNormalTexture('base')] as $copy) {
            self::assertSame('orm', $copy->ormTexture);
            self::assertSame(0.5, $copy->occlusionStrength);
            self::assertSame('glow', $copy->emissionTexture);
            self::assertSame(2.0, $copy->emission->r);
            self::assertSame('grain', $copy->detailNormalTexture);
            self::assertSame(12.0, $copy->detailNormalScale);
            self::assertSame(0.75, $copy->detailNormalIntensity);
        }

        $stripped = $material->withOrmTexture(null)->withEmissionTexture(null)->withDetailNormal(null);
        foreach (MaterialMap::cases() as $map) {
            self::assertNull($map->textureOf($stripped));
        }
        self::assertSame(2.0, $stripped->emission->r, 'removing the map keeps the emission factor');
        self::assertSame(1.0, (new Material())->withOrmTexture('orm', 7.0)->occlusionStrength);
    }

    public function testNothingIsAllocatedWithoutANeed(): void
    {
        ProcModeShaderRegistry::setTextureUnits(16);

        self::assertSame([], ProcModeShaderRegistry::materialMapSlots([]));
    }

    public function testMapsTakeTheFreeSnippetSlotsOnSixteenUnits(): void
    {
        ProcModeShaderRegistry::setTextureUnits(16);

        self::assertSame(
            ['ORM_MAP' => 14, 'EMISSION_MAP' => 13, 'DETAIL_NORMAL_MAP' => 12],
            ProcModeShaderRegistry::materialMapSlots(MaterialMap::cases()),
        );
        // The order of MaterialMap::cases() decides, not the order asked in.
        self::assertSame(
            ['ORM_MAP' => 14, 'DETAIL_NORMAL_MAP' => 13],
            ProcModeShaderRegistry::materialMapSlots([MaterialMap::DetailNormal, MaterialMap::Orm]),
        );
    }

    public function testSnippetSamplersComeFirstAndTheDetailMapYieldsFirst(): void
    {
        ProcModeShaderRegistry::setTextureUnits(16);
        $budget = ProcModeShaderRegistry::samplerBudget();
        ProcModeShaderRegistry::declareSampler('u_tex_a');
        // 12 registers, 8 engine samplers (the normal map included): one snippet sampler leaves three.
        self::assertSame($budget, ProcModeShaderRegistry::samplerBudget(), 'maps take nothing from the snippet budget');
        self::assertSame(
            ['ORM_MAP' => 14, 'EMISSION_MAP' => 13, 'DETAIL_NORMAL_MAP' => 11],
            ProcModeShaderRegistry::materialMapSlots(MaterialMap::cases()),
        );

        ProcModeShaderRegistry::declareSampler('u_tex_b');
        self::assertSame(['ORM_MAP' => 14, 'EMISSION_MAP' => 11], ProcModeShaderRegistry::materialMapSlots(MaterialMap::cases()));

        ProcModeShaderRegistry::declareSampler('u_tex_c');
        self::assertSame(['ORM_MAP' => 11], ProcModeShaderRegistry::materialMapSlots(MaterialMap::cases()));

        ProcModeShaderRegistry::declareSampler('u_tex_d');
        // The fourth takes the normal map's slot (and register): one register is free again, but
        // slot 14 holds a snippet sampler, so only the scene depth's unit is left.
        self::assertSame(['ORM_MAP' => 11], ProcModeShaderRegistry::materialMapSlots(MaterialMap::cases()));
    }

    public function testTheSceneDepthKeepsItsUnitAndRegister(): void
    {
        ProcModeShaderRegistry::setTextureUnits(16);
        ProcModeShaderRegistry::declareSampler('u_tex_a');
        ProcModeShaderRegistry::requireSceneDepth();

        self::assertSame(['ORM_MAP' => 14, 'EMISSION_MAP' => 13], ProcModeShaderRegistry::materialMapSlots(MaterialMap::cases()));
    }

    public function testManyUnitsGiveTheMapsUnitsOfTheirOwn(): void
    {
        ProcModeShaderRegistry::setTextureUnits(32);
        foreach (['u_tex_a', 'u_tex_b', 'u_tex_c', 'u_tex_d'] as $name) {
            ProcModeShaderRegistry::declareSampler($name);
        }

        self::assertSame(
            ['ORM_MAP' => 30, 'EMISSION_MAP' => 29, 'DETAIL_NORMAL_MAP' => 28],
            ProcModeShaderRegistry::materialMapSlots(MaterialMap::cases()),
        );
    }

    public function testEveryMapGuardIsClosedByNameAndItsSamplerInside(): void
    {
        $frag = str_replace("\r\n", "\n", (string) file_get_contents(dirname(__DIR__, 2) . '/resources/shaders/source/vio/mesh3d.frag.glsl'));
        foreach (MaterialMap::cases() as $map) {
            self::assertSame(substr_count($frag, '#ifdef ' . $map->define()), substr_count($frag, '#endif // ' . $map->define()), $map->define());
            $without = ShaderVariantRegistryTest::preprocess($frag);
            self::assertStringNotContainsString($map->sampler(), $without, 'no sampler without its define');
            // Declared after every other sampler, so a program without it keeps its registers.
            self::assertGreaterThan(strpos($frag, 'uniform sampler2D u_cloud_shadow_map;'), strpos($frag, 'uniform sampler2D ' . $map->sampler() . ';'));
        }
    }
}
