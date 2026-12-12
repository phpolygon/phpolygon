<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Geometry\SphereMesh;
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
use PHPolygon\Rendering\ProcModeShaderRegistry;
use PHPolygon\Rendering\Quality\AntiAliasing;
use PHPolygon\Rendering\Quality\ScreenSpaceAO;
use PHPolygon\Rendering\Quality\ShadowQuality;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\VioRenderer3D;

/**
 * PHPOLYGON_PERF_PROGRAM_CACHE changes how often uniforms are handed to a program, never what is drawn.
 * The transparent pass switches from the base program to the grid-less twin at its first draw; that draw
 * is a closed mesh whose far faces come first (cull front, then back). With the switch at 0 the variant
 * switch used to report "bound the first cull" after binding the previous cull (none), so the far-face
 * pass was skipped and the first closed transparent mesh of a frame was drawn unculled, then again with
 * back faces culled: its blend was heavier than the same mesh drawn later.
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioProgramCacheGlassTest extends TestCase
{
    private const SIZE = 96;

    private ?\VioContext $ctx = null;
    private string|false $env = false;

    protected function setUp(): void
    {
        $options = getenv('PHPOLYGON_TEST_VIO_FXC') === '1' ? [] : ['shader_model' => 6];
        $ctx = VioTestContext::create(self::SIZE, self::SIZE, $options + ['shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache']);
        if ($ctx === null) {
            $this->markTestSkipped('vio_create(headless) unavailable');
        }
        $this->ctx = $ctx;
        $this->env = getenv('PHPOLYGON_PERF_PROGRAM_CACHE');
        MeshRegistry::clear();
        MaterialRegistry::clear();
        ProcModeShaderRegistry::clear();
        MeshRegistry::register('floor', BoxMesh::generate(40.0, 0.1, 40.0));
        MeshRegistry::register('box', BoxMesh::generate(1.0, 1.0, 1.0));
        MeshRegistry::register('sphere', SphereMesh::generate(1.0, 16, 24));
        MaterialRegistry::register('white', new Material(albedo: new Color(0.9, 0.9, 0.9), roughness: 1.0, useEnvironmentMap: false));
        MaterialRegistry::register('red', new Material(albedo: new Color(0.9, 0.1, 0.1), roughness: 0.6, useEnvironmentMap: false));
        MaterialRegistry::register('pane', new Material(albedo: new Color(0.6, 0.8, 1.0), roughness: 0.1, alpha: 0.3, useEnvironmentMap: false));
        MaterialRegistry::register('glass_ball', new Material(
            albedo: new Color(0.8, 0.9, 1.0),
            roughness: 0.05,
            alpha: 0.3,
            clearcoat: 1.0,
            refraction: 0.3,
            frost: 0.2,
        ));
    }

    protected function tearDown(): void
    {
        putenv($this->env === false ? 'PHPOLYGON_PERF_PROGRAM_CACHE' : 'PHPOLYGON_PERF_PROGRAM_CACHE=' . $this->env);
        MaterialRegistry::clear();
        MeshRegistry::clear();
        ProcModeShaderRegistry::clear();
        if ($this->ctx !== null) {
            vio_destroy($this->ctx);
            $this->ctx = null;
        }
    }

    private function scene(float $ballY, bool $glassFirst): RenderCommandList
    {
        $list = new RenderCommandList();
        $list->add(new SetCamera(
            Mat4::lookAt(new Vec3(0.0, 5.0, 8.0), new Vec3(0.0, 1.0, 0.0), new Vec3(0.0, 1.0, 0.0)),
            Mat4::perspective(deg2rad(60.0), 1.0, 0.1, 80.0),
        ));
        $list->add(new SetAmbientLight(new Color(0.3, 0.3, 0.35), 0.5));
        $list->add(new SetDirectionalLight(new Vec3(-0.4, -1.0, -0.3), new Color(1.0, 0.95, 0.9), 2.0));
        $list->add(new DrawMesh('floor', 'white', Mat4::translation(0.0, -0.05, 0.0)));
        for ($i = 0; $i < 5; $i++) {
            $list->add(new DrawMesh('box', 'red', Mat4::translation(-3.0 + $i * 1.5, 0.5, -1.0)));
        }
        // The transparent draws are sorted far to near: the sphere (z 0) comes before the panes (z 1.5).
        $list->add(new DrawMesh('box', 'pane', Mat4::translation(-1.0, 1.0, 1.5)));
        $list->add(new DrawMesh('sphere', 'glass_ball', Mat4::translation(0.0, $ballY, $glassFirst ? -2.0 : 0.0)->multiply(Mat4::scaling(1.5, 1.5, 1.5))));
        $list->add(new DrawMesh('box', 'pane', Mat4::translation(2.0, 1.0, 1.5)));

        return $list;
    }

    /** @return list<string> md5 per frame */
    private function sequence(?string $cache, bool $temporal, bool $glassFirst): array
    {
        if ($cache === null) {
            putenv('PHPOLYGON_PERF_PROGRAM_CACHE');
        } else {
            putenv('PHPOLYGON_PERF_PROGRAM_CACHE=' . $cache);
        }
        $renderer = new VioRenderer3D($this->ctx ?? throw new \LogicException('no context'), self::SIZE, self::SIZE);
        $renderer->applySettings(new GraphicsSettings(
            shadowQuality: $temporal ? ShadowQuality::Off : ShadowQuality::High,
            ambientOcclusion: ScreenSpaceAO::Off,
            antiAliasing: $temporal ? AntiAliasing::Taa : AntiAliasing::Off,
            bloom: false,
        ));
        $frames = [];
        foreach ([1.5, 1.5, 1.5, 1.7, 1.7] as $y) {
            $frames[] = md5($renderer->renderToImage($this->scene($y, $glassFirst), self::SIZE, self::SIZE, new Color(0.0, 0.0, 0.0)));
        }

        return $frames;
    }

    public function testTheProgramCacheRendersTheBytesOfTheUncachedPath(): void
    {
        foreach ([false, true] as $temporal) {
            foreach ([false, true] as $glassFirst) {
                $label = ($temporal ? 'TAA, MRT' : 'forward') . ($glassFirst ? ', sphere first' : ', panes first');
                $on = $this->sequence(null, $temporal, $glassFirst);
                self::assertSame($on, $this->sequence('0', $temporal, $glassFirst), 'program cache on vs off (' . $label . ')');
                self::assertSame($on, $this->sequence(null, $temporal, $glassFirst), 'on is deterministic (' . $label . ')');
            }
        }
    }
}
