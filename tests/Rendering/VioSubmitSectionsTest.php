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
use PHPolygon\Rendering\VioRenderer3D;
use PHPolygon\Runtime\PerfProfiler;

/**
 * The submit stretches of VioRenderer3D::render() are named sections that show up in the frame timeline
 * (begin/end pairs, not record() entries), so what the old "render3d.vio_submit self" hid is visible.
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioSubmitSectionsTest extends TestCase
{
    private ?\VioContext $ctx = null;
    private string|false $profileEnv = false;

    protected function setUp(): void
    {
        $ctx = VioTestContext::create(64, 64, ['shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache']);
        if ($ctx === null) {
            $this->markTestSkipped('vio_create(headless) unavailable');
        }
        $this->ctx = $ctx;
        $this->profileEnv = getenv('PHPOLYGON_PROFILE');
        MeshRegistry::clear();
        MaterialRegistry::clear();
        MeshRegistry::register('box', BoxMesh::generate(1.0, 1.0, 1.0));
        MaterialRegistry::register('red', new Material(albedo: new Color(0.9, 0.1, 0.1), useEnvironmentMap: false));
    }

    protected function tearDown(): void
    {
        putenv($this->profileEnv === false ? 'PHPOLYGON_PROFILE' : 'PHPOLYGON_PROFILE=' . $this->profileEnv);
        PerfProfiler::reset();
        MaterialRegistry::clear();
        MeshRegistry::clear();
        if ($this->ctx !== null) {
            vio_destroy($this->ctx);
        }
    }

    private function scene(): RenderCommandList
    {
        $list = new RenderCommandList();
        $list->add(new SetCamera(
            Mat4::lookAt(new Vec3(0.0, 5.0, 8.0), new Vec3(0.0, 0.0, 0.0), new Vec3(0.0, 1.0, 0.0)),
            Mat4::perspective(deg2rad(60.0), 1.0, 0.1, 80.0),
        ));
        $list->add(new SetAmbientLight(new Color(0.2, 0.2, 0.25), 0.3));
        $list->add(new SetDirectionalLight(new Vec3(-0.4, -1.0, -0.3), new Color(1.0, 0.95, 0.9), 2.0));
        for ($i = 0; $i < 4; $i++) {
            $list->add(new DrawMesh('box', 'red', Mat4::translation(-3.0 + $i * 2.0, 0.5, 0.0)));
        }

        return $list;
    }

    public function testTheSubmitStretchesAreTimelineSpans(): void
    {
        putenv('PHPOLYGON_PROFILE=1');
        PerfProfiler::reset();
        $renderer = new VioRenderer3D($this->ctx ?? throw new \LogicException('no context'), 64, 64);
        $renderer->applySettings(new GraphicsSettings(
            shadowQuality: ShadowQuality::Low,
            ambientOcclusion: ScreenSpaceAO::Off,
            antiAliasing: AntiAliasing::Off,
            bloom: false,
        ));
        $renderer->renderToImage($this->scene(), 64, 64, new Color(0.0, 0.0, 0.0)); // warm-up frame
        PerfProfiler::startTimeline(frames: 1, skip: 0);
        PerfProfiler::frameMark();
        $renderer->renderToImage($this->scene(), 64, 64, new Color(0.0, 0.0, 0.0));
        PerfProfiler::frameMark();
        $timeline = PerfProfiler::stopTimeline();

        $names = array_unique(array_column($timeline['events'], 'name'));
        foreach ([
            'render3d.submit.head', 'render3d.submit.state', 'render3d.submit.frame_setup', 'render3d.submit.mrt_setup',
            'render3d.submit.batch_cull', 'render3d.submit.sky', 'render3d.submit.opaque_setup', 'render3d.submit.opaque_loop',
            'render3d.submit.opaque_extras', 'render3d.submit.post_scene',
        ] as $section) {
            self::assertContains($section, $names, "{$section} is a timeline span");
        }
        // The opaque parts nest under the opaque pass.
        $opaque = array_values(array_filter($timeline['events'], static fn (array $e): bool => $e['name'] === 'render3d.submit.opaque'));
        $loop = array_values(array_filter($timeline['events'], static fn (array $e): bool => $e['name'] === 'render3d.submit.opaque_loop'));
        self::assertNotEmpty($opaque);
        self::assertNotEmpty($loop);
        self::assertGreaterThan($opaque[0]['depth'], $loop[0]['depth']);
    }
}
