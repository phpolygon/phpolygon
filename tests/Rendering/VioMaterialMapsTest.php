<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\Attributes\DataProvider;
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
use PHPolygon\Rendering\MaterialMap;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\ProcModeShaderRegistry;
use PHPolygon\Rendering\Quality\AntiAliasing;
use PHPolygon\Rendering\Quality\ScreenSpaceAO;
use PHPolygon\Rendering\Quality\ScreenSpaceReflections;
use PHPolygon\Rendering\Quality\ShaderQuality;
use PHPolygon\Rendering\Quality\ShadowQuality;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\VioRenderer3D;
use PHPolygon\Rendering\VioTextureManager;

/**
 * Material::$ormTexture, $emissionTexture and $detailNormalTexture on the vio mesh shader. The
 * reference of a map is the same surface described without it: a uniform ORM texture against the
 * same constants, a uniform emission texture against the same emission colour, a detail normal map
 * of scale 1 against the same map as base normal map.
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioMaterialMapsTest extends TestCase
{
    private const SIZE = 64;

    private ?\VioContext $ctx = null;
    private VioRenderer3D $renderer;
    private VioTextureManager $textures;
    private GraphicsSettings $settings;
    /** G-buffer reflectivity at the image centre after the last temporal shot. */
    private ?float $reflectivity = null;

    protected function setUp(): void
    {
        MeshRegistry::clear();
        MaterialRegistry::clear();
        ProcModeShaderRegistry::clear();
        // A wall facing +Z with metric UVs, image row 0 = v 0 = top.
        MeshRegistry::register('wall', new MeshData(
            [-1.0, -1.0, 0.0, 1.0, -1.0, 0.0, 1.0, 1.0, 0.0, -1.0, 1.0, 0.0],
            array_merge(...array_fill(0, 4, [0.0, 0.0, 1.0])),
            [0.0, 1.0, 1.0, 1.0, 1.0, 0.0, 0.0, 0.0],
            [0, 1, 2, 0, 2, 3],
        ));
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

    /** @return array<string, array{GraphicsSettings}> */
    public static function paths(): array
    {
        $base = new GraphicsSettings(shadowQuality: ShadowQuality::Off, antiAliasing: AntiAliasing::Off, bloom: false, ambientOcclusion: ScreenSpaceAO::Off);

        return [
            'forward' => [$base],
            // SSAO + SSR: the MRT path where the backend has it, the G-buffer reads the ORM factors.
            'g-buffer' => [$base->with(ambientOcclusion: ScreenSpaceAO::Medium, ssr: ScreenSpaceReflections::High)],
            'temporal' => [$base->with(antiAliasing: AntiAliasing::Taa)],
            'bindless' => [$base->with(bindlessMaterials: true)],
        ];
    }

    public function testWithoutAMaterialNamingOneNoMapIsCompiled(): void
    {
        $this->boot(self::paths()['forward'][0]);
        $this->shot(new Material(albedo: new Color(0.5, 0.5, 0.5)));

        self::assertSame([], $this->renderer->activeMaterialMaps());
    }

    #[DataProvider('paths')]
    public function testAUniformOrmTextureReadsLikeTheSameConstants(GraphicsSettings $settings): void
    {
        $this->boot($settings);
        $this->texture('orm', 255, 102, 204);

        $constants = new Material(albedo: new Color(0.8, 0.5, 0.2), roughness: 102 / 255, metallic: 204 / 255, useEnvironmentMap: false);
        $reference = $this->shot($constants);
        $plain = $this->shot(new Material(albedo: new Color(0.8, 0.5, 0.2), roughness: 1.0, metallic: 1.0, useEnvironmentMap: false));
        $mapped = $this->shot(new Material(albedo: new Color(0.8, 0.5, 0.2), roughness: 1.0, metallic: 1.0, useEnvironmentMap: false, ormTexture: 'orm'));
        $this->assertDrawn(MaterialMap::Orm);
        if ($settings->ssr !== ScreenSpaceReflections::Off && vio_backend_name($this->ctx) !== 'opengl') {
            self::assertTrue($this->renderer->mrtActive(), 'the G-buffer case takes the MRT path');
        }
        if ($this->reflectivity !== null) {
            // The G-buffer the reflections read follows the texture: metallic * (1 - roughness).
            self::assertEqualsWithDelta(204 / 255 * (1.0 - 102 / 255), $this->reflectivity, 0.005);
        }

        $toReference = $this->maxDiff($mapped, $reference);
        $toPlain = $this->maxDiff($plain, $reference);
        fprintf(STDERR, "[orm] max byte difference mapped/constants %d, without map %d\n", $toReference, $toPlain);
        self::assertGreaterThan(10, $toPlain, 'the constants chosen do change the image');
        self::assertLessThanOrEqual(1, $toReference);
    }

    public function testOcclusionDarkensAmbientLightOnly(): void
    {
        $this->boot(self::paths()['forward'][0]);
        $this->texture('occluded', 64, 255, 255);
        $material = new Material(albedo: new Color(0.7, 0.7, 0.7), roughness: 0.9, useEnvironmentMap: false);
        $mapped = $material->withOrmTexture('occluded');

        $open = $this->mean($this->shot($material, sun: 0.0, ambient: 0.8));
        $occluded = $this->shot($mapped, sun: 0.0, ambient: 0.8);
        $this->assertDrawn(MaterialMap::Orm);
        // The same radiance without a map: the ambient light turned down by the texel.
        $dimmed = $this->shot($material, sun: 0.0, ambient: 0.8 * 64 / 255);
        $half = $this->mean($this->shot($material->withOrmTexture('occluded', 0.5), sun: 0.0, ambient: 0.8));
        $none = $this->shot($material->withOrmTexture('occluded', 0.0), sun: 0.0, ambient: 0.8);
        $untouched = $this->shot($material, sun: 0.0, ambient: 0.8);
        fprintf(STDERR, "[occlusion] open %.1f, strength 0.5 %.1f, strength 1 %.1f\n", $open, $half, $this->mean($occluded));

        self::assertLessThanOrEqual(1, $this->maxDiff($occluded, $dimmed));
        self::assertLessThanOrEqual(1, $this->maxDiff($none, $untouched));
        self::assertGreaterThan($this->mean($occluded) + 10.0, $half);
        self::assertLessThan($open - 10.0, $half);

        // Direct light is not occlusion's business.
        $sunlit = $this->shot($material, sun: 1.0, ambient: 0.0);
        $sunlitMapped = $this->shot($mapped, sun: 1.0, ambient: 0.0);
        self::assertLessThanOrEqual(1, $this->maxDiff($sunlit, $sunlitMapped));
    }

    #[DataProvider('paths')]
    public function testTheEmissionTextureColoursTheGlow(GraphicsSettings $settings): void
    {
        $this->boot($settings);
        // Left half red, right half green.
        $px = '';
        for ($y = 0; $y < 8; $y++) {
            $px .= str_repeat("\xff\x00\x00\xff", 4) . str_repeat("\x00\xff\x00\xff", 4);
        }
        $this->textures->loadRgba('halves', 8, 8, $px);
        $this->texture('grey', 128, 128, 128);
        $dark = new Material(albedo: new Color(0.0, 0.0, 0.0), roughness: 1.0, emission: new Color(0.9, 0.9, 0.9), useEnvironmentMap: false);

        $coloured = $this->shot($dark->withEmissionTexture('halves'), sun: 0.0, ambient: 0.0);
        $this->assertDrawn(MaterialMap::Emission);
        [$lr, $lg] = $this->pixel($coloured, 20, 32);
        [$rr, $rg] = $this->pixel($coloured, 44, 32);
        fprintf(STDERR, "[emission] left r %d g %d, right r %d g %d\n", $lr, $lg, $rr, $rg);
        self::assertGreaterThan($lg + 80, $lr, 'left glows red');
        self::assertGreaterThan($rr + 80, $rg, 'right glows green');

        $grey = $this->shot($dark->withEmissionTexture('grey'), sun: 0.0, ambient: 0.0);
        $constant = $this->shot($dark->withEmission(new Color(0.9 * 128 / 255, 0.9 * 128 / 255, 0.9 * 128 / 255)), sun: 0.0, ambient: 0.0);
        self::assertLessThanOrEqual(1, $this->maxDiff($grey, $constant));

        $unlit = $this->shot($dark->withEmission(new Color(0.0, 0.0, 0.0))->withEmissionTexture('halves'), sun: 0.0, ambient: 0.0);
        self::assertLessThanOrEqual(1, $this->pixel($unlit, 20, 32)[0], 'without an emission factor nothing glows');

        $missing = $this->shot($dark->withEmissionTexture('no-such-texture'), sun: 0.0, ambient: 0.0);
        self::assertLessThanOrEqual(1, $this->pixel($missing, 20, 32)[0], 'a texture that does not load emits nothing');
    }

    public function testTheDetailNormalMapTiles(): void
    {
        $this->boot(self::paths()['forward'][0]);
        // x leans one way on the left half of the texture, the other way on the right half.
        $px = '';
        for ($y = 0; $y < 16; $y++) {
            for ($x = 0; $x < 16; $x++) {
                $nx = $x < 8 ? 0.5 : -0.5;
                $l = sqrt($nx * $nx + 1.0);
                $px .= chr((int) round(($nx / $l * 0.5 + 0.5) * 255)) . chr(128) . chr((int) round((1.0 / $l * 0.5 + 0.5) * 255)) . "\xff";
            }
        }
        // A repeating texture, as a file or KTX2 loads: loadRgba() clamps to the edge and cannot tile.
        $ramp = vio_texture($this->ctx, ['data' => $px, 'width' => 16, 'height' => 16]);
        self::assertNotFalse($ramp);
        $this->renderer->registerGpuTexture('ramp', $ramp);
        $this->texture('flat', 128, 128, 255);
        $material = new Material(albedo: new Color(0.5, 0.5, 0.5), roughness: 0.9, useEnvironmentMap: false);
        $light = new Vec3(-0.7, -0.1, -0.7);

        $plain = $this->shot($material, light: $light);
        $asBase = $this->shot($material->withNormalTexture('ramp'), light: $light);
        $once = $this->shot($material->withDetailNormal('ramp', 1.0), light: $light);
        $this->assertDrawn(MaterialMap::DetailNormal);
        $four = $this->shot($material->withDetailNormal('ramp', 4.0), light: $light);
        $off = $this->shot($material->withDetailNormal('ramp', 4.0, 0.0), light: $light);
        $overBase = $this->shot($material->withNormalTexture('ramp')->withDetailNormal('flat', 4.0), light: $light);
        $both = $this->shot($material->withNormalTexture('ramp')->withDetailNormal('ramp', 4.0), light: $light);

        fprintf(STDERR, "[detail] edges along the middle row: plain %d, scale 1 %d, scale 4 %d, over base %d\n",
            $this->edges($plain), $this->edges($once), $this->edges($four), $this->edges($both));
        self::assertSame(0, $this->edges($plain));
        self::assertSame(1, $this->edges($once));
        self::assertSame(7, $this->edges($four), 'four repetitions of two halves');
        self::assertLessThanOrEqual(1, $this->maxDiff($off, $plain));
        // Scale 1 over a plain surface is the same map read as base normal map (mip footprints aside).
        self::assertLessThanOrEqual(2, $this->maxDiff($once, $asBase));
        // A flat detail map leaves the base normal map alone, a bumpy one adds to it.
        self::assertLessThanOrEqual(2, $this->maxDiff($overBase, $asBase));
        // Both at once: neither the base map alone nor the detail alone.
        self::assertGreaterThan(10, $this->maxDiff($both, $asBase));
        self::assertGreaterThan(10, $this->maxDiff($both, $four));
    }

    public function testTheLiteTierKeepsOrmAndEmissionButNoDetail(): void
    {
        $this->boot(self::paths()['forward'][0]->with(shaderQuality: ShaderQuality::Lite));
        $this->texture('occluded', 0, 255, 255);
        $this->texture('red', 255, 0, 0);
        $this->texture('lean', 200, 128, 230);
        $material = new Material(albedo: new Color(0.7, 0.7, 0.7), roughness: 0.9, useEnvironmentMap: false);

        $open = $this->mean($this->shot($material, sun: 0.0, ambient: 0.8));
        $occluded = $this->mean($this->shot($material->withOrmTexture('occluded'), sun: 0.0, ambient: 0.8));
        $glow = $this->pixel($this->shot($material->withEmissionTexture('red', new Color(1.0, 1.0, 1.0)), sun: 0.0, ambient: 0.0), 32, 32);
        self::assertLessThan($open - 30.0, $occluded);
        self::assertGreaterThan($glow[1] + 80, $glow[0]);
        $plain = $this->shot($material);
        $detail = $this->shot($material->withDetailNormal('lean'));
        self::assertSame($plain, $detail);
    }

    /** Snippets that fill the slots leave the maps without a unit; the frame still draws, the glow stays off. */
    public function testWithoutAFreeUnitTheMaterialDrawsWithoutTheMap(): void
    {
        $this->boot(self::paths()['forward'][0]);
        self::assertNotNull($this->ctx);
        if (!function_exists('vio_texture_units') || vio_texture_units($this->ctx)['units'] > 20) {
            $this->markTestSkipped('this context has units to spare for the maps');
        }
        unset($this->renderer);
        // 12 ordinary registers, 8 of the engine, 3 of snippets and the scene depth: none left.
        foreach (['u_tex_a', 'u_tex_b', 'u_tex_c'] as $name) {
            ProcModeShaderRegistry::declareSampler($name);
        }
        ProcModeShaderRegistry::requireSceneDepth();
        $this->startRenderer(self::paths()['forward'][0]);
        $this->texture('red', 255, 0, 0);
        $material = new Material(albedo: new Color(0.0, 0.0, 0.0), roughness: 1.0, useEnvironmentMap: false);

        $image = $this->shot($material->withEmissionTexture('red', new Color(1.0, 1.0, 1.0)), sun: 0.0, ambient: 0.0);

        self::assertSame([], $this->renderer->activeMaterialMaps());
        self::assertLessThanOrEqual(1, $this->pixel($image, 32, 32)[0]);
    }

    /** Four samplers a game declares plus every map: what a program of this context holds must compile. */
    public function testMapsBesideSnippetSamplersAndTheSceneDepthCompile(): void
    {
        $this->boot(self::paths()['forward'][0]);
        unset($this->renderer);
        ProcModeShaderRegistry::declareSampler('u_tex_a');
        ProcModeShaderRegistry::requireSceneDepth();
        $this->startRenderer(self::paths()['forward'][0]);
        $this->texture('white', 255, 255, 255);
        $material = (new Material())->withOrmTexture('white')->withEmissionTexture('white')->withDetailNormal('white');

        $this->shot($material);

        $expected = ProcModeShaderRegistry::materialMapSlots(MaterialMap::cases());
        self::assertGreaterThanOrEqual(2, count($expected));
        self::assertSame(array_keys($expected), array_map(static fn (MaterialMap $m): string => $m->value, $this->renderer->activeMaterialMaps()), 'a program that failed to compile would have dropped them');
    }

    private function boot(GraphicsSettings $settings): void
    {
        $this->ctx = VioTestContext::create(self::SIZE, self::SIZE, ['shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache']);
        if ($this->ctx === null) {
            $this->markTestSkipped('vio_create(headless) unavailable');
        }
        $this->startRenderer($settings);
        if (ProcModeShaderRegistry::samplerRegisters() < ProcModeShaderRegistry::SAMPLER_REGISTERS_2_40) {
            $this->markTestSkipped('no material maps with this php-vio');
        }
        if ($settings->bindlessMaterials && !$this->renderer->bindlessSupported()) {
            $this->markTestSkipped('no bindless materials on this backend');
        }
    }

    private function startRenderer(GraphicsSettings $settings): void
    {
        self::assertNotNull($this->ctx);
        $this->settings = $settings;
        $this->textures = new VioTextureManager($this->ctx);
        $this->renderer = new VioRenderer3D($this->ctx, self::SIZE, self::SIZE);
        $this->renderer->setTextureManager($this->textures);
        $this->renderer->applySettings($settings);
    }

    private function assertDrawn(MaterialMap $map): void
    {
        self::assertContains($map, $this->renderer->activeMaterialMaps(), 'the program was built with the map');
    }

    private function texture(string $id, int $r, int $g, int $b): void
    {
        $this->textures->loadRgba($id, 4, 4, str_repeat(chr($r) . chr($g) . chr($b) . "\xff", 16));
    }

    private function shot(Material $material, float $sun = 1.0, float $ambient = 0.15, ?Vec3 $light = null): string
    {
        MaterialRegistry::register('surface', $material);
        $list = new RenderCommandList();
        $list->add(new SetCamera(Mat4::lookAt(new Vec3(0.0, 0.0, 3.0), new Vec3(0.0, 0.0, 0.0), new Vec3(0.0, 1.0, 0.0)), Mat4::perspective(0.8, 1.0, 0.1, 10.0)));
        $list->add(new SetAmbientLight(new Color(1.0, 1.0, 1.0), $ambient));
        $list->add(new SetDirectionalLight($light ?? new Vec3(-0.3, -0.4, -0.85), new Color(1.0, 1.0, 1.0), $sun));
        $list->add(new DrawMesh('wall', 'surface', Mat4::identity()));

        if ($this->settings->antiAliasing !== AntiAliasing::Taa) {
            return $this->renderer->renderToImage($list, self::SIZE, self::SIZE, new Color(0.0, 0.0, 0.0));
        }

        return $this->temporalFrames($list);
    }

    /**
     * renderToImage() takes no temporal path: whole frames, on a renderer of their own so that every
     * shot sees the same jitter phase and no history of another material.
     */
    private function temporalFrames(RenderCommandList $list): string
    {
        self::assertNotNull($this->ctx);
        $this->renderer = new VioRenderer3D($this->ctx, self::SIZE, self::SIZE);
        $this->renderer->setTextureManager($this->textures);
        $this->renderer->applySettings($this->settings);
        for ($i = 0; $i < 3; $i++) {
            $this->renderer->setAnimationTime(0.0);
            vio_begin($this->ctx);
            $this->renderer->beginFrame();
            $this->renderer->render($list);
            $this->renderer->endFrame();
            vio_end($this->ctx);
        }
        $image = vio_read_pixels($this->ctx);
        self::assertIsString($image);
        $target = $this->renderer->motionVectorTarget();
        if ($target !== null) {
            $gbuffer = vio_read_render_target($target, -1, 3, ['raw' => true]);
            self::assertIsString($gbuffer);
            $this->reflectivity = self::half(substr($gbuffer, (self::SIZE / 2 * self::SIZE + self::SIZE / 2) * 8 + 4, 2));
        }

        return $image;
    }

    private static function half(string $bytes): float
    {
        $h = unpack('v', $bytes)[1];
        $exponent = ($h >> 10) & 0x1f;
        $mantissa = $h & 0x3ff;
        $value = $exponent === 0 ? $mantissa * 2 ** -24 : (1024 + $mantissa) * 2 ** ($exponent - 25);

        return ($h & 0x8000) !== 0 ? -$value : $value;
    }

    private function maxDiff(string $a, string $b): int
    {
        $max = 0;
        for ($i = 0, $n = strlen($a); $i < $n; $i++) {
            $max = max($max, abs(ord($a[$i]) - ord($b[$i])));
        }

        return $max;
    }

    /** Mean green of the middle of the wall. */
    private function mean(string $img): float
    {
        $s = 0;
        for ($y = 20; $y < 44; $y++) {
            for ($x = 20; $x < 44; $x++) {
                $s += $this->pixel($img, $x, $y)[1];
            }
        }

        return $s / 576;
    }

    /** @return array{int, int, int} */
    private function pixel(string $img, int $x, int $y): array
    {
        $i = ($y * self::SIZE + $x) * 4;

        return [ord($img[$i]), ord($img[$i + 1]), ord($img[$i + 2])];
    }

    /** Brightness steps along the middle row of the wall. */
    private function edges(string $img): int
    {
        $row = [];
        for ($x = 0; $x < self::SIZE; $x++) {
            $v = $this->pixel($img, $x, 32)[1];
            if ($v > 0) {
                $row[] = $v;
            }
        }
        $row = array_slice($row, 1, -1);
        $threshold = (max($row) + min($row)) / 2;
        if (max($row) - min($row) < 10) {
            return 0;
        }
        $edges = 0;
        for ($i = 1; $i < count($row); $i++) {
            $edges += (($row[$i] > $threshold) !== ($row[$i - 1] > $threshold)) ? 1 : 0;
        }

        return $edges;
    }
}
