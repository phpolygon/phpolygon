<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Geometry\PlaneMesh;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\DrawMeshInstanced;
use PHPolygon\Rendering\Command\SetAmbientLight;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\Quality\AntiAliasing;
use PHPolygon\Rendering\Quality\ScreenSpaceAO;
use PHPolygon\Rendering\Quality\ShadowQuality;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\VioRenderer3D;

/**
 * A decal exactly on top of a ground plane, seen from a person's height over 20 m .. 700 m and from high above: without
 * an offset the later-drawn one of two coplanar surfaces wins (or they flicker); with Material::$depthBias the decal wins
 * at every distance, on the plain path, with the depth prepass and instanced.
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioDepthBiasTest extends TestCase
{
    private const SIZE = 128;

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
        // 40 m wide, 800 m long: the near edge is 10 m, the far one 810 m from the camera.
        MeshRegistry::register('strip', PlaneMesh::generate(40.0, 800.0));
        MaterialRegistry::register('a_ground', new Material(albedo: new Color(0.0, 0.0, 0.0), emission: new Color(0.0, 0.9, 0.0), useEnvironmentMap: false));
    }

    protected function tearDown(): void
    {
        MaterialRegistry::clear();
        MeshRegistry::clear();
        if ($this->ctx !== null) {
            vio_destroy($this->ctx);
            $this->ctx = null;
        }
    }

    private function renderer(bool $prepass): VioRenderer3D
    {
        self::assertNotNull($this->ctx);
        $renderer = new VioRenderer3D($this->ctx, self::SIZE, self::SIZE);
        $renderer->applySettings(new GraphicsSettings(
            shadowQuality: ShadowQuality::Off,
            ambientOcclusion: ScreenSpaceAO::Off,
            antiAliasing: AntiAliasing::Off,
            bloom: false,
            depthPrepass: $prepass,
        ));

        return $renderer;
    }

    /**
     * The decal and the ground on the very same plane; the draw sorts by material id, so the decal ('z_...') comes after the ground and, with equal depths, would lose: only an offset can bring it through.
     *
     * @return array{int, int} pixels that show the decal, pixels that show the ground
     */
    private function frame(VioRenderer3D $renderer, float $decalBias, bool $instanced, float $eyeHeight): array
    {
        MaterialRegistry::register('z_decal', (new Material(albedo: new Color(0.0, 0.0, 0.0), emission: new Color(0.9, 0.0, 0.9), useEnvironmentMap: false))->withDepthBias($decalBias));
        $list = new RenderCommandList();
        $list->add(new SetCamera(
            Mat4::lookAt(new Vec3(0.0, $eyeHeight, 0.0), new Vec3(0.0, 0.0, -300.0), new Vec3(0.0, 1.0, 0.0)),
            Mat4::perspective(1.0, 1.0, 0.3, 900.0),
        ));
        $list->add(new SetAmbientLight(new Color(1.0, 1.0, 1.0), 0.4));
        $at = Mat4::translation(0.0, 0.0, -410.0);
        $list->add($instanced ? new DrawMeshInstanced('strip', 'z_decal', [$at]) : new DrawMesh('strip', 'z_decal', $at));
        $list->add(new DrawMesh('strip', 'a_ground', $at));
        $image = $renderer->renderToImage($list, self::SIZE, self::SIZE);

        $decal = 0;
        $ground = 0;
        for ($p = 0; $p < self::SIZE * self::SIZE; $p++) {
            $r = ord($image[$p * 4]);
            $g = ord($image[$p * 4 + 1]);
            if ($r > 120 && $g < 60) {
                $decal++;
            } elseif ($g > 120 && $r < 60) {
                $ground++;
            }
        }

        return [$decal, $ground];
    }

    /** @return iterable<string, array{bool, bool, float}> */
    public static function views(): iterable
    {
        yield 'plain, eye height' => [false, false, 1.7];
        yield 'prepass, eye height' => [true, false, 1.7];
        yield 'instanced, eye height' => [false, true, 1.7];
        yield 'prepass and instanced, eye height' => [true, true, 1.7];
        yield 'plain, from a tower' => [false, false, 60.0];
        yield 'prepass, from a tower' => [true, false, 60.0];
    }

    #[DataProvider('views')]
    public function testTheDecalWinsAtEveryDistance(bool $prepass, bool $instanced, float $eyeHeight): void
    {
        $renderer = $this->renderer($prepass);
        [$decal, $ground] = $this->frame($renderer, -4.0, $instanced, $eyeHeight);

        self::assertGreaterThan(1500, $decal + $ground, 'the strip is on screen');
        self::assertSame(0, $ground, 'ground pixels show through the decal');
    }

    public function testWithoutAnOffsetTheLaterSurfaceDoesNotWin(): void
    {
        [$decal, $ground] = $this->frame($this->renderer(false), 0.0, false, 1.7);

        self::assertGreaterThan(1500, $decal + $ground);
        self::assertGreaterThan($decal, $ground, 'without an offset the later-drawn ground wins: the test would prove nothing otherwise');
    }
}


