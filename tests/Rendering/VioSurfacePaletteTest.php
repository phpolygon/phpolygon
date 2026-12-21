<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use PHPolygon\Geometry\MeshData;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\SetAmbientLight;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\Command\SetDirectionalLight;
use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\PaletteEntry;
use PHPolygon\Rendering\ProcModeShaderRegistry;
use PHPolygon\Rendering\Quality\AntiAliasing;
use PHPolygon\Rendering\Quality\ScreenSpaceAO;
use PHPolygon\Rendering\Quality\ShadowQuality;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\SurfacePalette;
use PHPolygon\Rendering\VioRenderer3D;
use PHPolygon\Rendering\VioTextureManager;

/**
 * A mesh whose parts read cells of a {@see SurfacePalette} draws like the same parts with a material each: albedo,
 * roughness and metallic per entry, near and far (the cell is read at mip 0 however small it is on screen).
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioSurfacePaletteTest extends TestCase
{
    private const SIZE = 64;

    private ?\VioContext $ctx = null;
    private VioRenderer3D $renderer;
    private VioTextureManager $textures;

    protected function setUp(): void
    {
        MeshRegistry::clear();
        MaterialRegistry::clear();
        ProcModeShaderRegistry::clear();
    }

    protected function tearDown(): void
    {
        unset($this->renderer, $this->textures);
        if ($this->ctx !== null) {
            vio_destroy($this->ctx);
            $this->ctx = null;
        }
        MaterialRegistry::clear();
        MeshRegistry::clear();
        ProcModeShaderRegistry::clear();
    }

    private static function quad(float $x0, float $x1, float $u, float $v): MeshData
    {
        return new MeshData(
            [$x0, -0.5, 0.0, $x1, -0.5, 0.0, $x1, 0.5, 0.0, $x0, 0.5, 0.0],
            array_merge(...array_fill(0, 4, [0.0, 0.0, 1.0])),
            [$u, $v, $u, $v, $u, $v, $u, $v],
            [0, 1, 2, 0, 2, 3],
        );
    }

    public function testPaletteDrawsLikeOneMaterialPerEntry(): void
    {
        $this->ctx = VioTestContext::create(self::SIZE, self::SIZE, ['shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache']);
        if ($this->ctx === null) {
            $this->markTestSkipped('vio_create(headless) unavailable');
        }
        $settings = new GraphicsSettings(shadowQuality: ShadowQuality::Off, antiAliasing: AntiAliasing::Off, bloom: false, ambientOcclusion: ScreenSpaceAO::Off);
        $this->textures = new VioTextureManager($this->ctx);
        $this->renderer = new VioRenderer3D($this->ctx, self::SIZE, self::SIZE);
        $this->renderer->setTextureManager($this->textures);
        $this->renderer->applySettings($settings);
        if (ProcModeShaderRegistry::samplerRegisters() < ProcModeShaderRegistry::SAMPLER_REGISTERS_2_40) {
            $this->markTestSkipped('no material maps with this php-vio');
        }

        $skin = new Material(albedo: new Color(0.55, 0.32, 0.22), roughness: 0.6, useEnvironmentMap: false);
        $steel = new Material(albedo: new Color(0.7, 0.72, 0.75), roughness: 0.3, metallic: 1.0, useEnvironmentMap: false);
        $palette = SurfacePalette::of(['skin' => PaletteEntry::fromMaterial($skin), 'steel' => PaletteEntry::fromMaterial($steel)]);
        $palette->install($this->textures, 'pal');
        // The environment is off for both sides, so the comparison is about the palette alone.
        $paletteMaterial = $this->withoutEnvironment('pal');

        [$su, $sv] = $palette->uv('skin');
        [$tu, $tv] = $palette->uv('steel');
        MeshRegistry::register('ref_l', self::quad(-0.9, 0.0, 0.5, 0.5));
        MeshRegistry::register('ref_r', self::quad(0.0, 0.9, 0.5, 0.5));
        MeshRegistry::register('pal_l', self::quad(-0.9, 0.0, $su, $sv));
        MeshRegistry::register('pal_r', self::quad(0.0, 0.9, $tu, $tv));
        MaterialRegistry::register('skin', $skin);
        MaterialRegistry::register('steel', $steel);
        MaterialRegistry::register('pal', $paletteMaterial);

        foreach ([1.0, 0.04] as $scale) {
            $reference = $this->shot([['ref_l', 'skin'], ['ref_r', 'steel']], $scale);
            $mapped = $this->shot([['pal_l', 'pal'], ['pal_r', 'pal']], $scale);
            $diff = $this->maxDiff($reference, $mapped);
            fprintf(STDERR, "[palette] scale %.2f: max byte difference to one material per entry %d\n", $scale, $diff);
            self::assertContains(\PHPolygon\Rendering\MaterialMap::Orm, $this->renderer->activeMaterialMaps());
            if ($scale === 1.0) {
                self::assertGreaterThan(20, $this->maxDiff($reference, str_repeat("\0", strlen($reference))), 'something is drawn');
            }
            // 8-bit albedo in sRGB, 8-bit roughness and metallic: a few levels, not a different look.
            self::assertLessThanOrEqual(6, $diff, "scale {$scale}");
        }
    }

    private function withoutEnvironment(string $id): Material
    {
        $m = MaterialRegistry::get($id);
        self::assertNotNull($m);
        $copy = new Material(
            albedo: $m->albedo,
            roughness: $m->roughness,
            metallic: $m->metallic,
            useEnvironmentMap: false,
            albedoTexture: $m->albedoTexture,
            mipBias: $m->mipBias,
            albedoSrgb: $m->albedoSrgb,
        );

        return $copy->withOrmTexture($m->ormTexture, 0.0);
    }

    /** @param list<array{string, string}> $draws */
    private function shot(array $draws, float $scale): string
    {
        $list = new RenderCommandList();
        $list->add(new SetCamera(Mat4::lookAt(new Vec3(0.0, 0.0, 3.0), new Vec3(0.0, 0.0, 0.0), new Vec3(0.0, 1.0, 0.0)), Mat4::perspective(0.8, 1.0, 0.1, 10.0)));
        $list->add(new SetAmbientLight(new Color(1.0, 1.0, 1.0), 0.15));
        $list->add(new SetDirectionalLight(new Vec3(-0.3, -0.4, -0.85), new Color(1.0, 1.0, 1.0), 1.0));
        foreach ($draws as [$mesh, $material]) {
            $list->add(new DrawMesh($mesh, $material, Mat4::scaling($scale, $scale, $scale)));
        }

        return $this->renderer->renderToImage($list, self::SIZE, self::SIZE, new Color(0.0, 0.0, 0.0));
    }

    private function maxDiff(string $a, string $b): int
    {
        $max = 0;
        for ($i = 0, $n = strlen($a); $i < $n; $i++) {
            $max = max($max, abs(ord($a[$i]) - ord($b[$i])));
        }

        return $max;
    }
}
