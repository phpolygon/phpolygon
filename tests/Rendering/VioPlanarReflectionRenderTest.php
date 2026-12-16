<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\SetAmbientLight;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\ProcModeRegistry;
use PHPolygon\Rendering\ProcModeShaderRegistry;
use PHPolygon\Rendering\Quality\AntiAliasing;
use PHPolygon\Rendering\Quality\ScreenSpaceAO;
use PHPolygon\Rendering\Quality\ShadowQuality;
use PHPolygon\Rendering\Reflection\PlanarReflection;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\VioRenderer3D;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/** A water surface reads the mirrored scene, frame after frame, opaque or blended, also while the mirror is switched per frame. */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioPlanarReflectionRenderTest extends TestCase
{
    private const SIZE = 128;

    /** @return iterable<string, array{float, bool}> */
    public static function cases(): iterable
    {
        yield 'opaque, own variant' => [1.0, true];
        yield 'blended, own variant' => [0.8, true];
        yield 'opaque, base program' => [1.0, false];
        yield 'blended, base program' => [0.8, false];
        yield 'blended, variant, samplers before' => [0.8, true];
        yield 'opaque, variant, samplers before' => [1.0, true];
        yield 'blended, variant, samplers before, model 6' => [0.8, true];
        yield 'blended, variant, TAA' => [0.8, true, new GraphicsSettings(antiAliasing: AntiAliasing::Taa)];
        yield 'blended, variant, defaults' => [0.8, true, new GraphicsSettings()];
        yield 'blended, variant, render scale and SSAO' => [0.8, true, new GraphicsSettings(renderScale: 0.67, antiAliasing: AntiAliasing::Fxaa, ambientOcclusion: ScreenSpaceAO::High)];
    }

    #[DataProvider('cases')]
    public function testTheWaterShowsTheMirroredSceneAndTheFallbackElsewhere(float $alpha, bool $variant, ?GraphicsSettings $settings = null): void
    {
        // Shader model 6 offers hundreds of texture units on D3D12, which moves the normal map out of the snippets' way.
        $crowdedModel6 = str_contains((string) $this->dataName(), 'model 6');
        $ctx = VioTestContext::create(self::SIZE, self::SIZE, ['shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache'] + ($crowdedModel6 ? ['shader_model' => 6] : []));
        if ($ctx === null) {
            $this->markTestSkipped('vio_create(headless) unavailable');
        }
        MeshRegistry::clear();
        MaterialRegistry::clear();
        ProcModeRegistry::clear();
        ProcModeShaderRegistry::clear();
        PlanarReflection::clear();
        MeshRegistry::register('water', BoxMesh::generate(12.0, 0.02, 12.0));
        MeshRegistry::register('post', BoxMesh::generate(1.0, 2.0, 1.0));
        MaterialRegistry::register('water', new Material(albedo: new Color(0.1, 0.2, 0.3), alpha: $alpha));
        MaterialRegistry::register('red', new Material(albedo: new Color(0.0, 0.0, 0.0), emission: new Color(1.0, 0.0, 0.0)));
        ProcModeRegistry::map('water', 9);
        // With $crowded the water reads three samplers declared before the mirror, two of them cubemaps.
        $crowded = str_contains((string) $this->dataName(), 'samplers before');
        $extra = '';
        if ($crowded) {
            ProcModeShaderRegistry::declareSampler('u_test_coast');
            ProcModeShaderRegistry::declareSampler('u_test_cube_a', cube: true);
            ProcModeShaderRegistry::declareSampler('u_test_cube_b', cube: true);
            $extra = " + 0.001 * (texture(u_test_coast, v_uv).rgb + texture(u_test_cube_a, vec3(0.0, 1.0, 0.0)).rgb + texture(u_test_cube_b, vec3(0.0, 1.0, 0.0)).rgb)";
        }
        ProcModeShaderRegistry::registerGlsl(9, '', "    if (u_proc_mode == 9) {\n        frag_color = outputColor(planarReflectionSample(vec3(0.0, 1.0, 0.0), 0.0, vec3(0.0, 0.0, 0.2)){$extra}, alpha);\n        return;\n");
        if ($variant) {
            ProcModeShaderRegistry::defineVariant('watervariant', [9]);
        }
        PlanarReflection::register();
        PlanarReflection::enable(0.0, 1.0);
        try {
            $renderer = new VioRenderer3D($ctx, self::SIZE, self::SIZE);
            $renderer->applySettings($settings ?? new GraphicsSettings(shadowQuality: ShadowQuality::Off, antiAliasing: AntiAliasing::Off, ambientOcclusion: ScreenSpaceAO::Off, bloom: false));
            $l = new RenderCommandList();
            $l->add(new SetCamera(Mat4::lookAt(new Vec3(0.0, 3.0, 6.0), new Vec3(0.0, 0.0, 0.0), new Vec3(0.0, 1.0, 0.0)), Mat4::perspective(deg2rad(50.0), 1.0, 0.1, 60.0)));
            $l->add(new SetAmbientLight(new Color(1.0, 1.0, 1.0), 0.1));
            $l->add(new DrawMesh('water', 'water', Mat4::translation(0.0, -0.01, 0.0)));
            $l->add(new DrawMesh('post', 'red', Mat4::translation(0.0, 1.0, -1.0)));
            // A game gates the mirror per frame: off and on again must follow at once.
            foreach ([true, false, true, false, true] as $i => $on) {
                $frame = $i + 1;
                $on ? PlanarReflection::enable(0.0, 1.0) : PlanarReflection::disable();
                $img = $renderer->renderToImage($l, self::SIZE, self::SIZE, new Color(0.0, 0.0, 0.0));
                $at = static function (int $x, int $y) use ($img): array {
                    $o = ($y * self::SIZE + $x) * 4;

                    return [ord($img[$o]), ord($img[$o + 1]), ord($img[$o + 2])];
                };
                // Down the middle below the post: its mirror image. Far to the side: nothing mirrored, the fallback.
                [$mr, $mg] = $at(64, 80);
                [$fr, $fg, $fb] = $at(12, 90);
                fprintf(STDERR, "[planar] alpha %.1f %s frame %d: below the post (%d,%d), open water (%d,%d,%d)\n", $alpha, $variant ? 'variant' : 'base', $frame, $mr, $mg, $fr, $fg, $fb);
                if (!$on) {
                    self::assertLessThan(60, $mr, "frame $frame: switched off, the fallback");
                    continue;
                }
                self::assertGreaterThan(100, $mr, "frame $frame: the post is mirrored");
                self::assertLessThan(100, $mg, "frame $frame: not white");
                self::assertLessThan(60, $fr + $fg, "frame $frame: open water shows the fallback");
                self::assertGreaterThan(40, $fb);
            }
        } finally {
            PlanarReflection::clear();
            ProcModeRegistry::clear();
            ProcModeShaderRegistry::clear();
            MaterialRegistry::clear();
            MeshRegistry::clear();
            vio_destroy($ctx);
        }
    }

    /** A water surface above the plane (a wave crest, a raised pool) is not part of the mirror image. */
    public function testReflectiveWaterIsLeftOutOfTheMirrorImage(): void
    {
        $ctx = VioTestContext::create(self::SIZE, self::SIZE, ['shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache']);
        if ($ctx === null) {
            $this->markTestSkipped('vio_create(headless) unavailable');
        }
        MeshRegistry::clear();
        MaterialRegistry::clear();
        ProcModeRegistry::clear();
        ProcModeShaderRegistry::clear();
        PlanarReflection::clear();
        MeshRegistry::register('water', BoxMesh::generate(12.0, 0.02, 12.0));
        MeshRegistry::register('slab', BoxMesh::generate(2.0, 0.2, 2.0));
        MaterialRegistry::register('water', new Material(albedo: new Color(0.1, 0.2, 0.3)));
        MaterialRegistry::register('crest', new Material(albedo: new Color(0.0, 0.0, 0.0), emission: new Color(1.0, 0.0, 0.0)));
        ProcModeShaderRegistry::registerGlsl(9, '', "    if (u_proc_mode == 9) {\n        frag_color = outputColor(planarReflectionSample(vec3(0.0, 1.0, 0.0), 0.0, vec3(0.0, 0.0, 0.2)), 1.0);\n        return;\n");
        ProcModeShaderRegistry::registerGlsl(2, '', "    if (u_proc_mode == 2) {\n        frag_color = outputColor(vec3(1.0, 0.0, 0.0), 1.0);\n        return;\n");
        PlanarReflection::register();
        PlanarReflection::enable(0.0, 1.0);
        try {
            $renderer = new VioRenderer3D($ctx, self::SIZE, self::SIZE);
            $renderer->applySettings(new GraphicsSettings(shadowQuality: ShadowQuality::Off, antiAliasing: AntiAliasing::Off, ambientOcclusion: ScreenSpaceAO::Off, bloom: false));
            // Red pixels in the lower half: the mirror image of the red slab that floats above the plane.
            $mirrored = static function (bool $asWater) use ($renderer): int {
                ProcModeRegistry::clear();
                ProcModeRegistry::map('water', 9);
                if ($asWater) {
                    ProcModeRegistry::map('crest', 2);
                }
                $l = new RenderCommandList();
                $l->add(new SetCamera(Mat4::lookAt(new Vec3(0.0, 3.0, 6.0), new Vec3(0.0, 0.0, 0.0), new Vec3(0.0, 1.0, 0.0)), Mat4::perspective(deg2rad(50.0), 1.0, 0.1, 60.0)));
                $l->add(new SetAmbientLight(new Color(1.0, 1.0, 1.0), 0.1));
                $l->add(new DrawMesh('water', 'water', Mat4::translation(0.0, -0.01, 0.0)));
                $l->add(new DrawMesh('slab', 'crest', Mat4::translation(0.0, 1.0, -1.0)));
                $img = $renderer->renderToImage($l, self::SIZE, self::SIZE, new Color(0.0, 0.0, 0.0));
                $red = 0;
                for ($y = 70; $y < self::SIZE; $y++) {
                    for ($x = 0; $x < self::SIZE; $x++) {
                        $o = ($y * self::SIZE + $x) * 4;
                        $red += ord($img[$o]) > 100 && ord($img[$o + 1]) < 100 ? 1 : 0;
                    }
                }

                return $red;
            };

            $solid = $mirrored(false);
            $water = $mirrored(true);
            fprintf(STDERR, "[planar] mirrored red pixels of the slab: ordinary %d, as water %d\n", $solid, $water);
            self::assertGreaterThan(50, $solid, 'an ordinary surface above the plane is mirrored');
            self::assertSame(0, $water, 'a reflective water surface is not');
        } finally {
            PlanarReflection::clear();
            ProcModeRegistry::clear();
            ProcModeShaderRegistry::clear();
            MaterialRegistry::clear();
            MeshRegistry::clear();
            vio_destroy($ctx);
        }
    }
}
