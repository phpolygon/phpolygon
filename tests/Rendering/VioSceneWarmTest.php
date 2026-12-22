<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use PHPolygon\Component\Camera3DComponent;
use PHPolygon\Component\DirectionalLight;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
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
use PHPolygon\Rendering\NullRenderer3D;
use PHPolygon\Rendering\ProcModeShaderRegistry;
use PHPolygon\Rendering\Quality\ShadowQuality;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\VioRenderer3D;
use PHPolygon\System\Camera3DSystem;
use PHPolygon\System\Renderer3DSystem;
use PHPolygon\System\Transform3DSystem;
use PHPolygon\Visibility\VisibilityService;

/**
 * VioRenderer3D::warmScene() and Renderer3DSystem's dry run: the first frame of a scene builds its shadow
 * resources and its visibility structure behind a loading screen instead of inside the first visible frame,
 * without changing what that frame draws. Which adapter ran is the machine's.
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioSceneWarmTest extends TestCase
{
    private const SIZE = 64;

    private ?\VioContext $ctx = null;

    protected function setUp(): void
    {
        $ctx = VioTestContext::create(self::SIZE, self::SIZE, ['shader_model' => 6, 'shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache']);
        if ($ctx === null) {
            $this->markTestSkipped('vio_create(headless) unavailable');
        }
        $this->ctx = $ctx;
        $this->clearRegistries();
        MaterialRegistry::register('m', new Material(albedo: new Color(0.8, 0.5, 0.3), useEnvironmentMap: false));
        MaterialRegistry::register('g', new Material(albedo: new Color(0.9, 0.9, 0.9), useEnvironmentMap: false));
        MeshRegistry::register('ground', BoxMesh::generate(8.0, 0.1, 8.0));
        MeshRegistry::register('box', BoxMesh::generate(0.6, 1.2, 0.6));
    }

    protected function tearDown(): void
    {
        $this->clearRegistries();
        if ($this->ctx !== null) {
            vio_destroy($this->ctx);
            $this->ctx = null;
        }
    }

    private function clearRegistries(): void
    {
        MaterialRegistry::clear();
        MeshRegistry::clear();
        ProcModeShaderRegistry::clear();
    }

    private function renderer(): VioRenderer3D
    {
        self::assertNotNull($this->ctx);
        $r = new VioRenderer3D($this->ctx, self::SIZE, self::SIZE);
        $r->applySettings(new GraphicsSettings(shadowQuality: ShadowQuality::Medium, bloom: false));
        foreach ($r->warmMaterialPrograms() as $_) {
        }

        return $r;
    }

    private static function list(): RenderCommandList
    {
        $list = new RenderCommandList();
        $list->add(new SetCamera(
            Mat4::lookAt(new Vec3(0.0, 3.0, 6.0), new Vec3(0.0, 0.0, 0.0), new Vec3(0.0, 1.0, 0.0)),
            Mat4::perspective(0.9, 1.0, 0.1, 60.0),
        ));
        $list->add(new SetAmbientLight(new Color(1.0, 1.0, 1.0), 0.3));
        $list->add(new SetDirectionalLight(new Vec3(0.3, -1.0, -0.2), new Color(1.0, 1.0, 1.0), 2.0));
        $list->add(new DrawMesh('ground', 'g', Mat4::translation(0.0, -0.05, 0.0)));
        foreach ([-2.0, 0.0, 2.0] as $x) {
            $list->add(new DrawMesh('box', 'm', Mat4::translation($x, 0.6, 0.0)));
        }

        return $list;
    }

    private static function sceneWorld(RenderCommandList $list, VioRenderer3D|NullRenderer3D $renderer): array
    {
        $world = new World();
        $world->addSystem(new Transform3DSystem());
        $world->addSystem(new Camera3DSystem($list, self::SIZE, self::SIZE));
        $sys = new Renderer3DSystem($renderer, $list);
        $world->addSystem($sys);
        $sun = $world->createEntity();
        $sun->attach(new Transform3D(position: new Vec3(0.0, 20.0, 0.0)));
        $sun->attach(new DirectionalLight(direction: new Vec3(0.3, -1.0, -0.2), color: new Color(1.0, 1.0, 1.0), intensity: 2.0));
        $cam = $world->createEntity();
        $cam->attach(new Transform3D(position: new Vec3(0.0, 3.0, 6.0)));
        $cam->attach(new Camera3DComponent());
        $ground = $world->createEntity();
        $ground->attach(new Transform3D(position: new Vec3(0.0, -0.05, 0.0)));
        $ground->attach(new MeshRenderer('ground', 'g'));
        foreach ([-2.0, 0.0, 2.0] as $x) {
            $e = $world->createEntity();
            $e->attach(new Transform3D(position: new Vec3($x, 0.6, 0.0)));
            $e->attach(new MeshRenderer('box', 'm'));
        }
        $world->update(0.0);

        return [$world, $sys];
    }

    public function testAWarmedSceneDrawsTheSameFirstFrameAsAColdOne(): void
    {
        $cold = $this->renderer()->renderToImage(self::list(), self::SIZE, self::SIZE, new Color(0.0, 0.0, 0.0));
        self::assertNotSame('', $cold);

        $r = $this->renderer();
        self::assertTrue($r->warmScene(self::list()), 'the dry run ran');
        $warmed = $r->renderToImage(self::list(), self::SIZE, self::SIZE, new Color(0.0, 0.0, 0.0));

        self::assertSame(md5($cold), md5($warmed), 'warming the scene does not change a pixel of the first frame');
    }

    public function testTheDryRunBuildsTheShadowPassAndLeavesNoClockBehind(): void
    {
        $r = $this->renderer();
        self::assertSame([], $r->shadowCascadeDrawStats()['draws'] ?? [], 'no shadow pass before');
        $time = new \ReflectionProperty($r, 'globalTime');
        $before = $time->getValue($r);

        self::assertTrue($r->warmScene(self::list()));

        self::assertNotSame([], $r->shadowCascadeDrawStats()['draws'], 'the shadow pass ran in the dry run');
        self::assertSame($before, $time->getValue($r), 'the animation clock is as the dry run found it');
    }

    public function testTheFirstFrameAfterTheDryRunCompilesNothingAndTheDryRunPresentsNothing(): void
    {
        $r = $this->renderer();
        $r->warmScene(self::list());
        $compiled = array_column($r->shaderCompileTimings(), 0);
        $r->renderToImage(self::list(), self::SIZE, self::SIZE, new Color(0.0, 0.0, 0.0));
        self::assertSame($compiled, array_column($r->shaderCompileTimings(), 0));
    }

    public function testADeferredProgramRefreshMakesTheDryRunReportThatItDidNothing(): void
    {
        $r = $this->renderer();
        $r->deferProgramRefresh(true);
        self::assertFalse($r->warmScene(self::list()));
        self::assertSame([], $r->shadowCascadeDrawStats()['draws'] ?? []);
    }

    public function testTheSystemDryRunBuildsVisibilityOnceAndSubmitsOnce(): void
    {
        $r = $this->renderer();
        $list = new RenderCommandList();
        [$world, $sys] = self::sceneWorld($list, $r);
        $service = VisibilityService::forWorld($world);
        self::assertSame(0, $service->memoStats()['viewMisses'], 'nothing classified yet');

        $sys->beginDryRun();
        $world->render();
        self::assertTrue($sys->finishDryRun(), 'the system handed its frame to the renderer');

        self::assertGreaterThan(0, $service->memoStats()['viewMisses'], 'the visibility structure was built by the dry run');
        self::assertSame([], $list->getCommands(), 'the list is empty again');
        self::assertNotSame([], $r->shadowCascadeDrawStats()['draws'], 'the shadow pass of the scene ran');
    }

    public function testTheSystemDryRunSubmitsNothingToARendererThatCannotWarm(): void
    {
        $spy = new class extends NullRenderer3D {
            public int $renders = 0;

            public function render(RenderCommandList $commands): void
            {
                $this->renders++;
            }
        };
        $list = new RenderCommandList();
        [$world, $sys] = self::sceneWorld($list, $spy);

        $sys->beginDryRun();
        $world->render();
        self::assertFalse($sys->finishDryRun());
        self::assertSame(0, $spy->renders, 'a dry run never submits a frame');
        self::assertSame([], $list->getCommands());

        // The next normal frame is the plain path again.
        $world->render();
        self::assertSame(1, $spy->renders);
    }
}
