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
use PHPolygon\Rendering\Command\SetDirectionalLight;
use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\Quality\AntiAliasing;
use PHPolygon\Rendering\Quality\ScreenSpaceAO;
use PHPolygon\Rendering\Quality\ShadowQuality;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\SurfaceVariation;
use PHPolygon\Rendering\VioRenderer3D;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * Surface variation on a tiled floor in world metres: tiles differ from one another and patches wear it, the draw stays one
 * call, a material without it and the switched-off effect give the old frame byte for byte. With
 * PHPOLYGON_TEST_IMAGE_DIR set the before / after frames of day, dusk and night are written there as PNG.
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioSurfaceVariationTest extends TestCase
{
    private const SIZE = 256;

    /** @var array<string, array{0: Vec3, 1: Color, 2: float, 3: float}> light direction, colour, intensity, ambient */
    private const LIGHTS = [
        'day' => [[-0.35, -0.9, -0.25], [1.0, 0.97, 0.9], 0.5, 0.12],
        'dusk' => [[-0.9, -0.28, -0.3], [1.0, 0.55, 0.3], 0.8, 0.15],
        'night' => [[-0.3, -0.8, -0.4], [0.35, 0.45, 0.8], 0.15, 0.06],
    ];

    public function testTilesDifferAndTheEffectCanBeSwitchedOff(): void
    {
        $ctx = VioTestContext::create(self::SIZE, self::SIZE, ['shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache']);
        if ($ctx === null) {
            $this->markTestSkipped('vio_create(headless) unavailable');
        }
        MeshRegistry::clear();
        MaterialRegistry::clear();
        MeshRegistry::register('floor', BoxMesh::generate(30.0, 0.2, 30.0));
        $base = (new Material(albedo: new Color(0.62, 0.58, 0.5), roughness: 0.85, normalPattern: 'bricks', normalScale: 1.4, normalIntensity: 0.45, useEnvironmentMap: false))
            ->withPatternWorldScale(1.0);
        MaterialRegistry::register('plain', $base);
        MaterialRegistry::register('varied', $base->withSurfaceVariation(SurfaceVariation::forBricks(1.4, 1.0, tint: 0.18, roughness: 0.12, tilt: 0.06, patches: 0.8, patchScale: 3.0, seed: 2.0)));
        try {
            $renderer = new VioRenderer3D($ctx, self::SIZE, self::SIZE);
            $settings = new GraphicsSettings(shadowQuality: ShadowQuality::Off, antiAliasing: AntiAliasing::Off, ambientOcclusion: ScreenSpaceAO::Off, bloom: false);
            $renderer->applySettings($settings);
            $shot = function (string $material, string $light) use ($renderer): string {
                [$dir, $col, $intensity, $ambient] = self::LIGHTS[$light];
                $l = new RenderCommandList();
                $l->add(new SetCamera(Mat4::lookAt(new Vec3(0.0, 4.0, 0.001), new Vec3(0.0, 0.0, 0.0), new Vec3(0.0, 1.0, 0.0)), Mat4::perspective(deg2rad(42.0), 1.0, 0.1, 60.0)));
                $l->add(new SetAmbientLight(new Color(1.0, 1.0, 1.0), $ambient));
                $l->add(new SetDirectionalLight((new Vec3(...$dir))->normalize(), new Color(...$col), $intensity));
                $l->add(new DrawMesh('floor', $material, Mat4::translation(0.0, -0.1, 0.0)));

                return $renderer->renderToImage($l, self::SIZE, self::SIZE, new Color(0.0, 0.0, 0.0));
            };
            $spread = static function (string $img): float {
                $n = 0;
                $s = 0.0;
                $s2 = 0.0;
                for ($y = 48; $y < 208; $y += 2) {
                    for ($x = 48; $x < 208; $x += 2) {
                        $v = ord($img[($y * self::SIZE + $x) * 4]);
                        $n++;
                        $s += $v;
                        $s2 += $v * $v;
                    }
                }
                $m = $s / $n;

                return sqrt(max(0.0, $s2 / $n - $m * $m));
            };

            $dir = getenv('PHPOLYGON_TEST_IMAGE_DIR');
            foreach (array_keys(self::LIGHTS) as $light) {
                $plain = $shot('plain', $light);
                $varied = $shot('varied', $light);
                fprintf(STDERR, "[surface-variation] %s: spread plain %.2f, varied %.2f\n", $light, $spread($plain), $spread($varied));
                self::assertNotSame($plain, $varied, "$light: the variation changes the frame");
                self::assertGreaterThan($spread($plain) + ($light === 'night' ? 0.15 : 0.8), $spread($varied), "$light: tiles differ from one another");
                if (is_string($dir) && $dir !== '' && function_exists('imagecreatetruecolor')) {
                    foreach (['before' => $plain, 'after' => $varied] as $name => $img) {
                        $png = imagecreatetruecolor(self::SIZE, self::SIZE);
                        for ($y = 0; $y < self::SIZE; $y++) {
                            for ($x = 0; $x < self::SIZE; $x++) {
                                $o = ($y * self::SIZE + $x) * 4;
                                imagesetpixel($png, $x, $y, (ord($img[$o]) << 16) | (ord($img[$o + 1]) << 8) | ord($img[$o + 2]));
                            }
                        }
                        @mkdir($dir, 0777, true);
                        imagepng($png, "{$dir}/paving-{$light}-{$name}.png");
                    }
                }
            }

            // Switched off the frame is the plain one; the same material without the setting stays what it was.
            $before = $shot('plain', 'day');
            $renderer->applySettings($settings->with(effects: [SurfaceVariation::EFFECT => false]));
            self::assertSame($before, $shot('varied', 'day'), 'the effect off: frames of the plain material');
            $renderer->applySettings($settings);
            self::assertSame($before, $shot('plain', 'day'), 'a material without it is unchanged');
        } finally {
            vio_destroy($ctx);
        }
    }
}
