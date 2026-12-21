<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\TextureManager;
use PHPolygon\Rendering\PaletteEntry;
use PHPolygon\Rendering\SurfacePalette;
use PHPUnit\Framework\TestCase;

final class SurfacePaletteTest extends TestCase
{
    protected function tearDown(): void
    {
        MaterialRegistry::clear();
    }

    private static function palette(): SurfacePalette
    {
        return SurfacePalette::of([
            'skin' => new PaletteEntry(new Color(0.8, 0.5, 0.4), roughness: 0.6),
            'cloth' => new PaletteEntry(new Color(0.1, 0.2, 0.7), roughness: 0.9),
            'buckle' => new PaletteEntry(new Color(0.9, 0.9, 0.9), roughness: 0.3, metallic: 1.0),
        ]);
    }

    public function testEveryEntryHasItsOwnCellCentreUv(): void
    {
        $p = self::palette();
        $seen = [];
        foreach ($p->keys() as $key) {
            [$u, $v] = $p->uv($key);
            self::assertGreaterThan(0.0, $u);
            self::assertLessThan(1.0, $u);
            self::assertGreaterThan(0.0, $v);
            self::assertLessThan(1.0, $v);
            $seen[] = round($u, 6) . ',' . round($v, 6);
        }
        self::assertCount(3, array_unique($seen));
    }

    public function testTexelAtTheUvHoldsTheEntry(): void
    {
        $p = self::palette();
        $albedo = $p->albedoRgba(false);
        $orm = $p->ormRgba();
        self::assertSame($p->width() * $p->height() * 4, strlen($albedo));
        self::assertSame(strlen($albedo), strlen($orm));
        foreach (['skin' => [0.8, 0.5, 0.4, 0.6, 0.0], 'cloth' => [0.1, 0.2, 0.7, 0.9, 0.0], 'buckle' => [0.9, 0.9, 0.9, 0.3, 1.0]] as $key => $want) {
            [$u, $v] = $p->uv($key);
            $x = (int) floor($u * $p->width());
            $y = (int) floor($v * $p->height());
            $o = ($y * $p->width() + $x) * 4;
            for ($c = 0; $c < 3; $c++) {
                self::assertEqualsWithDelta($want[$c], ord($albedo[$o + $c]) / 255.0, 0.5 / 255.0 + 1e-9);
            }
            self::assertEqualsWithDelta($want[3], ord($orm[$o + 1]) / 255.0, 0.5 / 255.0 + 1e-9, "roughness of $key");
            self::assertEqualsWithDelta($want[4], ord($orm[$o + 2]) / 255.0, 0.5 / 255.0 + 1e-9, "metallic of $key");
        }
    }

    public function testASrgbPaletteEncodesTheColour(): void
    {
        $p = self::palette();
        [$u, $v] = $p->uv('skin');
        $o = ((int) floor($v * $p->height()) * $p->width() + (int) floor($u * $p->width())) * 4;
        $linear = ord($p->albedoRgba(false)[$o]);
        $srgb = ord($p->albedoRgba(true)[$o]);
        self::assertGreaterThan($linear, $srgb);
    }

    public function testBytesAreStable(): void
    {
        self::assertSame(hash('xxh128', self::palette()->albedoRgba(true)), hash('xxh128', self::palette()->albedoRgba(true)));
        self::assertSame(self::palette()->fingerprint(), self::palette()->fingerprint());
        self::assertNotSame(
            self::palette()->fingerprint(),
            SurfacePalette::of(['skin' => new PaletteEntry(new Color(0.8, 0.5, 0.4), roughness: 0.61)])->fingerprint(),
        );
    }

    public function testManyEntriesWrapIntoRows(): void
    {
        $entries = [];
        for ($i = 0; $i < 1100; $i++) {
            $entries["e$i"] = new PaletteEntry(new Color(($i % 255) / 255.0, 0.0, 0.0));
        }
        $p = SurfacePalette::of($entries);
        self::assertSame(2, $p->height() / SurfacePalette::CELL);
        self::assertLessThanOrEqual(4096, $p->width());
        [$u, $v] = $p->uv('e1050');
        $o = ((int) floor($v * $p->height()) * $p->width() + (int) floor($u * $p->width())) * 4;
        self::assertEqualsWithDelta((1050 % 255) / 255.0, ord($p->albedoRgba(false)[$o]) / 255.0, 0.5 / 255.0 + 1e-9);
    }

    public function testEmissionIsCarriedOnlyWhenAnEntryEmits(): void
    {
        self::assertFalse(self::palette()->hasEmission());
        self::assertNull(self::palette()->emissionRgba());
        $p = SurfacePalette::of([
            'dull' => new PaletteEntry(new Color(0.5, 0.5, 0.5)),
            'lamp' => new PaletteEntry(new Color(0.5, 0.5, 0.5), emission: new Color(2.0, 1.0, 0.0)),
        ]);
        self::assertTrue($p->hasEmission());
        self::assertEqualsWithDelta(2.0, $p->emissionScale(), 1e-9);
        [$u, $v] = $p->uv('lamp');
        $o = ((int) floor($v * $p->height()) * $p->width() + (int) floor($u * $p->width())) * 4;
        $em = $p->emissionRgba();
        self::assertNotNull($em);
        self::assertSame(255, ord($em[$o]));
        self::assertEqualsWithDelta(0.5, ord($em[$o + 1]) / 255.0, 0.5 / 255.0 + 1e-9);
    }

    public function testMaterialReadsTheCellAtMipZeroAndFallsBackMatte(): void
    {
        $m = self::palette()->material('pal', true);
        self::assertSame('pal_albedo', $m->albedoTexture);
        self::assertSame('pal_orm', $m->ormTexture);
        self::assertTrue($m->albedoSrgb);
        self::assertLessThanOrEqual(-8.0, $m->mipBias);
        // Without its ORM map (a program that left it out) the figure must stay a matte, not a mirror.
        self::assertSame(1.0, $m->roughness);
        self::assertSame(1.0, $m->metallic, 'one entry is metallic');

        $plain = SurfacePalette::of(['a' => new PaletteEntry(new Color(0.5, 0.5, 0.5))])->material('pal', true);
        self::assertSame(0.0, $plain->metallic);
        self::assertNull($plain->emissionTexture);
    }

    public function testFromMaterialsTakesTheLooksOfRegisteredMaterials(): void
    {
        MaterialRegistry::register('m_skin', new Material(albedo: new Color(0.7, 0.5, 0.4), roughness: 0.55));
        MaterialRegistry::register('m_gem', new Material(albedo: new Color(0.1, 0.9, 0.2), roughness: 0.1, metallic: 0.5, emission: new Color(0.0, 1.0, 0.0)));
        $p = SurfacePalette::fromMaterials(['m_skin', 'm_gem']);
        self::assertSame(['m_skin', 'm_gem'], $p->keys());
        self::assertTrue($p->hasEmission());
        self::assertTrue($p->hasMetallic());
    }

    public function testAMaterialThePaletteCannotCarryIsRefused(): void
    {
        MaterialRegistry::register('m_glass', new Material(albedo: new Color(0.7, 0.8, 0.9), alpha: 0.3));
        MaterialRegistry::register('m_tex', (new Material())->withAlbedoTexture('face'));
        self::assertFalse(SurfacePalette::canCarry(MaterialRegistry::get('m_glass')));
        self::assertFalse(SurfacePalette::canCarry(MaterialRegistry::get('m_tex')));
        self::assertTrue(SurfacePalette::canCarry(new Material(albedo: new Color(0.5, 0.5, 0.5))));
        $this->expectException(\InvalidArgumentException::class);
        SurfacePalette::fromMaterials(['m_glass']);
    }

    public function testInstallLoadsTexturesAndRegistersTheMaterial(): void
    {
        $tm = new class extends TextureManager {
            /** @var array<string, int> */
            public array $loaded = [];

            public function loadRgba(string $id, int $width, int $height, string $rgba): ?\PHPolygon\Rendering\Texture
            {
                $this->loaded[$id] = strlen($rgba);

                return null;
            }

            public function loadRgbaSrgb(string $id, int $width, int $height, string $rgba): bool
            {
                $this->loaded[$id] = strlen($rgba);

                return true;
            }

            public function srgbAvailable(): bool
            {
                return true;
            }
        };
        $p = self::palette();
        $m = $p->install($tm, 'figure_palette');
        self::assertSame($m, MaterialRegistry::get('figure_palette'));
        self::assertArrayHasKey('figure_palette_albedo', $tm->loaded);
        self::assertArrayHasKey('figure_palette_orm', $tm->loaded);
        self::assertArrayNotHasKey('figure_palette_emission', $tm->loaded);
        self::assertTrue($m->albedoSrgb);
    }
}
