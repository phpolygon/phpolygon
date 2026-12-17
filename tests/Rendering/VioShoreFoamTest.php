<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\Command\SetShaderParameter;
use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\ProcModeRegistry;
use PHPolygon\Rendering\ProcModeShaderRegistry;
use PHPolygon\Rendering\Quality\AntiAliasing;
use PHPolygon\Rendering\Quality\ScreenSpaceAO;
use PHPolygon\Rendering\Quality\ShadowQuality;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\Water\WaterShading;
use PHPolygon\Terrain\CoastField;
use PHPolygon\Terrain\CoastTexture;
use PHPolygon\Rendering\VioRenderer3D;
use PHPolygon\Rendering\VioTextureManager;

/**
 * waterShoreFoam(): the shoreward bands carry their grain and break-up with them. A straight shore (land west of
 * x = 0, so the distance is x), bands of 4 m running shoreward at 2.5 m/s: after 2 s everything has moved 5 m
 * toward the land, so the image at t = 2 s equals the image at t = 0 shifted by 5 m (8 pixels of 0.625 m).
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioShoreFoamTest extends TestCase
{
    private const SIZE = 64;
    private const HALF = 20.0;

    private ?\VioContext $ctx = null;

    protected function setUp(): void
    {
        $ctx = VioTestContext::create(self::SIZE, self::SIZE, ['shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache']);
        if ($ctx === null) {
            $this->markTestSkipped('vio_create(headless) unavailable');
        }
        $this->ctx = $ctx;
        MeshRegistry::clear();
        MaterialRegistry::clear();
        ProcModeRegistry::clear();
        ProcModeShaderRegistry::clear();
        MeshRegistry::register('sea', BoxMesh::generate(2.0 * self::HALF, 0.1, 2.0 * self::HALF));
        MaterialRegistry::register('sea', new Material(albedo: new Color(1.0, 1.0, 1.0)));
        ProcModeRegistry::map('sea', 2);
        WaterShading::register();
        ProcModeShaderRegistry::declareUniform('u_test_time', 'float');
        ProcModeShaderRegistry::registerGlsl(
            2,
            '',
            "    if (u_proc_mode == 2) {\n"
            . "        vec3 c = waterCoast(v_worldPos.xz);\n"
            . "        float f = waterShoreFoam(v_worldPos.xz, c.x, u_test_time, vec4(1.5, 4.0, 2.5, 18.0));\n"
            . "        frag_color = outputColor(vec3(f), 1.0);\n"
            . "        return;\n"
            . "    } else",
        );
    }

    protected function tearDown(): void
    {
        ProcModeRegistry::clear();
        ProcModeShaderRegistry::clear();
        MaterialRegistry::clear();
        MeshRegistry::clear();
        if ($this->ctx !== null) {
            vio_destroy($this->ctx);
            $this->ctx = null;
        }
    }

    public function testTheFoamMovesWithItsBands(): void
    {
        self::assertNotNull($this->ctx);
        $renderer = new VioRenderer3D($this->ctx, self::SIZE, self::SIZE);
        $renderer->applySettings(new GraphicsSettings(shadowQuality: ShadowQuality::Off, antiAliasing: AntiAliasing::Off, ambientOcclusion: ScreenSpaceAO::Off, bloom: false));
        $h = self::HALF;
        $field = CoastField::waterline(static fn (float $x, float $z): float => $x < 0.0 ? 1.0 : -1.0, 0.0, -$h, $h, -$h, $h, 0.5);
        $coast = (new CoastTexture(-$h, -$h, $h, $h, 80, 80, 16.0, 16.0, 16.0))->addField($field)->bake(static fn (float $x, float $z): float => 10.0);

        $shot = function (float $t) use ($renderer, $coast, $h): string {
            $list = new RenderCommandList();
            $list->add(new SetCamera(
                Mat4::lookAt(new Vec3(0.0, 30.0, 0.0), new Vec3(0.0, 0.0, 0.0), new Vec3(0.0, 0.0, -1.0)),
                Mat4::orthographic(-$h, $h, -$h, $h, 1.0, 100.0),
            ));
            foreach (WaterShading::coastCommands($coast, 'coast') as $command) {
                $list->add($command);
            }
            $list->add(new SetShaderParameter('u_test_time', $t));
            $list->add(new DrawMesh('sea', 'sea', Mat4::identity()));

            return $renderer->renderToImage($list, self::SIZE, self::SIZE);
        };
        $textures = new VioTextureManager($this->ctx);
        self::assertNotNull($textures->loadRgba('coast', $coast->width, $coast->height, $coast->rgba()));
        $renderer->setTextureManager($textures);

        $a = $shot(0.0);
        $b = $shot(2.0);
        // Columns of water 4.5 .. 15 m from the shore (x = 4.5 .. 15 m: pixels 36 .. 52), away from the edge line.
        $moved = 0.0;
        $still = 0.0;
        $lit = 0;
        $n = 0;
        for ($y = 8; $y < 56; $y++) {
            for ($x = 40; $x < 48; $x++) {
                $o = fn (int $col): int => ord($a[($y * self::SIZE + $col) * 4]);
                $later = ord($b[($y * self::SIZE + $x) * 4]);
                $moved += abs($later - $o($x + 8));
                $still += abs($later - $o($x));
                $lit += $o($x + 8) > 60 ? 1 : 0;
                $n++;
            }
        }
        fprintf(STDERR, "[shore foam] mean |image(t=2) - image(t=0) shifted 5 m|: %.2f, unshifted: %.2f, lit pixels %d of %d\n", $moved / $n, $still / $n, $lit, $n);
        self::assertGreaterThan(20, $lit, 'the test window holds foam');
        self::assertLessThan($still / $n * 0.25, $moved / $n, 'the foam of t = 2 s is that of t = 0 moved 5 m shoreward');
    }
}
