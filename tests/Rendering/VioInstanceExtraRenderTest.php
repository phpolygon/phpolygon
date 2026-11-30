<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\DrawMeshInstanced;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\Command\SetDirectionalLight;
use PHPolygon\Rendering\CubemapRegistry;
use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\InstanceParams;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\ProcModeRegistry;
use PHPolygon\Rendering\ProcModeShaderRegistry;
use PHPolygon\Rendering\Quality\AntiAliasing;
use PHPolygon\Rendering\Quality\ShadowQuality;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\VioRenderer3D;

/**
 * The 4th per-instance float (m[15] = -value, read as v_instance_extra) and the packed velocity the vertex
 * stages extrapolate: the value reaches the fragment stage, the instance stays where its matrix puts it, and
 * an instance moved by velocity * time in the shader looks exactly like the same instance moved on the CPU,
 * in the colour pass, the G-buffer and the shadow map.
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioInstanceExtraRenderTest extends TestCase
{
    private const W = 96;
    private const H = 32;

    private ?\VioContext $ctx = null;

    protected function setUp(): void
    {
        $ctx = VioTestContext::create(self::W, self::H, ['shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache']);
        if ($ctx === null) {
            $this->markTestSkipped('vio_create(headless) unavailable');
        }
        $this->ctx = $ctx;
        MeshRegistry::clear();
        MaterialRegistry::clear();
        CubemapRegistry::clear();
        ProcModeRegistry::clear();
        ProcModeShaderRegistry::clear();
        MeshRegistry::register('box', BoxMesh::generate(1.0, 1.0, 1.0));
        MeshRegistry::register('floor', BoxMesh::generate(30.0, 0.1, 30.0));
        MaterialRegistry::register('shown', new Material(albedo: new Color(1.0, 1.0, 1.0)));
        MaterialRegistry::register('lit', new Material(albedo: new Color(0.8, 0.5, 0.3)));
        MaterialRegistry::register('ground', new Material(albedo: new Color(0.5, 0.5, 0.5), roughness: 1.0));
        ProcModeRegistry::map('shown', 3);
        ProcModeShaderRegistry::enableInstanceParams();
        ProcModeShaderRegistry::registerGlsl(
            3,
            '',
            "    if (u_proc_mode == 3) {\n"
            . "        frag_color = outputColor(vec3(v_instance_extra * 0.25, 0.0, 0.0), 1.0);\n"
            . "        return;\n"
            . "    } else",
        );
    }

    protected function tearDown(): void
    {
        putenv('PHPOLYGON_VIO_MRT');
        ProcModeRegistry::clear();
        ProcModeShaderRegistry::clear();
        MaterialRegistry::clear();
        MeshRegistry::clear();
        if ($this->ctx !== null) {
            vio_destroy($this->ctx);
            $this->ctx = null;
        }
    }

    /** @return array<string, array{0: string}> */
    public static function paths(): array
    {
        return ['forward' => ['0'], 'mrt' => ['1']];
    }

    private function renderer(string $mrt): VioRenderer3D
    {
        putenv('PHPOLYGON_VIO_MRT=' . $mrt);
        self::assertNotNull($this->ctx);
        $renderer = new VioRenderer3D($this->ctx, self::W, self::H);
        $renderer->applySettings(new GraphicsSettings(shadowQuality: ShadowQuality::High, antiAliasing: AntiAliasing::Off, bloom: false));

        return $renderer;
    }

    /** @param list<Mat4> $boxes */
    private static function list(string $material, array $boxes): RenderCommandList
    {
        $list = new RenderCommandList();
        $list->add(new SetCamera(Mat4::translation(0.0, 0.0, -6.0), Mat4::perspective(deg2rad(40.0), self::W / self::H, 0.1, 100.0)));
        $list->add(new SetDirectionalLight(new Vec3(-0.3, -1.0, -0.2), new Color(1.0, 1.0, 1.0), 2.0));
        $list->add(new DrawMesh('floor', 'ground', Mat4::translation(0.0, -1.0, 0.0)));
        $list->add(new DrawMeshInstanced('box', $material, $boxes));

        return $list;
    }

    #[DataProvider('paths')]
    public function testTheExtraReachesTheFragmentStageAndTheInstanceStaysInPlace(string $mrt): void
    {
        $renderer = $this->renderer($mrt);
        $rgba = $renderer->renderToImage(self::list('shown', [
            InstanceParams::withExtra(Mat4::translation(-2.0, 0.0, 0.0), 2.0),
            InstanceParams::withExtra(Mat4::translation(2.0, 0.0, 0.0), 0.0),
        ]), self::W, self::H, new Color(0.0, 0.0, 0.0, 1.0));

        $at = static fn (float $x): array => self::px($rgba, (int) round((1.0 + $x * 1.0 / (6.0 * tan(deg2rad(20.0)) * self::W / self::H)) * self::W / 2.0), self::H >> 1);
        $a = $at(-2.0);
        self::assertGreaterThan(60, $a[0], 'extra 2 -> red 0.5: ' . json_encode($a));
        self::assertLessThan(30, $a[1]);
        $b = $at(2.0);
        self::assertLessThan(30, $b[0], 'extra 0: nothing: ' . json_encode($b));
        self::assertLessThan(30, $at(0.0)[0], 'nothing between them');
    }

    #[DataProvider('paths')]
    public function testAnExtraDoesNotChangeWhereOrHowTheBoxIsLitOrShadowed(string $mrt): void
    {
        $renderer = $this->renderer($mrt);
        $black = new Color(0.0, 0.0, 0.0, 1.0);
        $plain = $renderer->renderToImage(self::list('lit', [Mat4::translation(-1.0, 0.0, 0.0), Mat4::translation(1.5, 0.3, 0.0)]), self::W, self::H, $black);
        $extra = $renderer->renderToImage(self::list('lit', [
            InstanceParams::withExtra(Mat4::translation(-1.0, 0.0, 0.0), 5.0),
            InstanceParams::withExtra(Mat4::translation(1.5, 0.3, 0.0), 9.0),
        ]), self::W, self::H, $black);

        self::assertSame(md5($plain), md5($extra), 'colour, G-buffer (AO) and shadow identical');
    }

    #[DataProvider('paths')]
    public function testShaderExtrapolationLooksLikeMovingTheInstanceOnTheCpu(string $mrt): void
    {
        $renderer = $this->renderer($mrt);
        $black = new Color(0.0, 0.0, 0.0, 1.0);
        $matrix = InstanceParams::withExtra(Mat4::translation(-2.0, 0.0, 0.0), InstanceParams::packVelocity(2.0, 1.0));

        $renderer->setInstanceMotion(0.0);
        $still = $renderer->renderToImage(self::list('lit', [$matrix]), self::W, self::H, $black);
        $renderer->setInstanceMotion(0.5);
        $moved = $renderer->renderToImage(self::list('lit', [$matrix]), self::W, self::H, $black);
        $renderer->setInstanceMotion(0.0);
        $byCpu = $renderer->renderToImage(self::list('lit', [InstanceParams::extrapolated($matrix, 0.5)]), self::W, self::H, $black);

        self::assertNotSame(md5($still), md5($moved), 'the instance moved');
        self::assertSame(md5($byCpu), md5($moved), 'the same pixels as a CPU-moved matrix (colour, G-buffer, shadow)');

        // And the extrapolation is off again with 0 seconds.
        self::assertSame(md5($still), md5($renderer->renderToImage(self::list('lit', [$matrix]), self::W, self::H, $black)));
    }

    /** @return list<int> */
    private static function px(string $rgba, int $x, int $y): array
    {
        return array_values((array) unpack('C4', substr($rgba, ($y * self::W + $x) * 4, 4)));
    }
}
