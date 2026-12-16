<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Geometry\SphereMesh;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\SetAmbientLight;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\Command\SetSkyColors;
use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\Quality\AntiAliasing;
use PHPolygon\Rendering\Quality\ScreenSpaceAO;
use PHPolygon\Rendering\Quality\ShadowQuality;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\VioRenderer3D;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/** SetSkyColors reaches the shader: the sky a smooth metal reflects (no cubemap, no SetSky) follows it, so a night sky is dark. */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioSkyColorsTest extends TestCase
{
    private const SIZE = 96;

    public function testTheReflectionFallbackFollowsTheSkyColorsOfTheFrame(): void
    {
        $ctx = VioTestContext::create(self::SIZE, self::SIZE, ['shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache']);
        if ($ctx === null) {
            $this->markTestSkipped('vio_create(headless) unavailable');
        }
        MeshRegistry::clear();
        MaterialRegistry::clear();
        MeshRegistry::register('ball', SphereMesh::generate(1.0, 24, 32));
        MaterialRegistry::register('mirror', new Material(albedo: new Color(0.9, 0.9, 0.9), roughness: 0.08, metallic: 1.0, useEnvironmentMap: true));
        try {
            $renderer = new VioRenderer3D($ctx, self::SIZE, self::SIZE);
            $renderer->applySettings(new GraphicsSettings(shadowQuality: ShadowQuality::Off, antiAliasing: AntiAliasing::Off, ambientOcclusion: ScreenSpaceAO::Off, bloom: false));
            $shot = function (?SetSkyColors $colors) use ($renderer): float {
                $l = new RenderCommandList();
                $l->add(new SetCamera(Mat4::lookAt(new Vec3(0.0, 0.0, 4.0), new Vec3(0.0, 0.0, 0.0), new Vec3(0.0, 1.0, 0.0)), Mat4::perspective(deg2rad(40.0), 1.0, 0.1, 60.0)));
                $l->add(new SetAmbientLight(new Color(1.0, 1.0, 1.0), 0.05));
                if ($colors !== null) {
                    $l->add($colors);
                }
                $l->add(new DrawMesh('ball', 'mirror', Mat4::identity()));
                $img = $renderer->renderToImage($l, self::SIZE, self::SIZE, new Color(0.0, 0.0, 0.0));
                $sum = 0;
                $n = 0;
                for ($y = 30; $y < 66; $y++) {
                    for ($x = 30; $x < 66; $x++) {
                        $o = ($y * self::SIZE + $x) * 4;
                        $sum += ord($img[$o]) + ord($img[$o + 1]) + ord($img[$o + 2]);
                        $n += 3;
                    }
                }

                return $sum / $n;
            };

            $day = $shot(null);
            $explicitDay = $shot(new SetSkyColors(new Color(0.55, 0.70, 0.85), new Color(0.85, 0.88, 0.92)));
            $night = $shot(new SetSkyColors(new Color(0.01, 0.015, 0.03), new Color(0.02, 0.025, 0.04)));
            fprintf(STDERR, "[sky-colors] mean of the reflecting ball: no command %.1f, day colours %.1f, night colours %.1f\n", $day, $explicitDay, $night);
            self::assertEqualsWithDelta($day, $explicitDay, 0.01, 'the default is the fixed day colours the renderer always used');
            self::assertLessThan($day * 0.25, $night, 'a night sky reflects dark');
            // Sticky like SetSky: a frame without the command keeps the last one.
            self::assertEqualsWithDelta($night, $shot(null), 0.01);
        } finally {
            vio_destroy($ctx);
        }
    }
}
