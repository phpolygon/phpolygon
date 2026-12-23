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
use PHPolygon\Rendering\Command\AddPointLight;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\DrawMeshInstanced;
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
 * The CPU submit switches of the 3D renderer (PHPOLYGON_PERF_RUN_HOIST, _LEAN_DRAW, _VARIANT_MEMO,
 * _NORMAL_MATRIX, _SHADOW_MEMO, _POINT_FRAME) change how draws are submitted, never what is
 * drawn: every combination renders the same bytes, and each switch at 0 restores the earlier
 * path (its counters show it).
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioSubmitHoistTest extends TestCase
{
    private const SIZE = 96;
    private const SWITCHES = [
        'PHPOLYGON_PERF_RUN_HOIST',
        'PHPOLYGON_PERF_LEAN_DRAW',
        'PHPOLYGON_PERF_VARIANT_MEMO',
        'PHPOLYGON_PERF_NORMAL_MATRIX',
        'PHPOLYGON_PERF_SHADOW_MEMO',
        'PHPOLYGON_PERF_POINT_FRAME',
    ];

    private ?\VioContext $ctx = null;
    private VioRenderer3D $renderer;
    /** @var array<string, string|false> */
    private array $env = [];

    protected function setUp(): void
    {
        $ctx = VioTestContext::create(self::SIZE, self::SIZE, ['shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache']);
        if ($ctx === null) {
            $this->markTestSkipped('vio_create(headless) unavailable');
        }
        $this->ctx = $ctx;
        foreach ([...self::SWITCHES, 'PHPOLYGON_PROFILE'] as $name) {
            $this->env[$name] = getenv($name);
        }
        MeshRegistry::clear();
        MaterialRegistry::clear();
        MeshRegistry::register('floor', BoxMesh::generate(40.0, 0.1, 40.0));
        MeshRegistry::register('box', BoxMesh::generate(1.0, 1.0, 1.0));
        MeshRegistry::register('slab', BoxMesh::generate(1.0, 0.2, 1.0));
        MaterialRegistry::register('white', new Material(albedo: new Color(0.9, 0.9, 0.9), roughness: 1.0, useEnvironmentMap: false));
        MaterialRegistry::register('red', new Material(albedo: new Color(0.9, 0.1, 0.1), roughness: 0.6, useEnvironmentMap: false));
        MaterialRegistry::register('blue', new Material(albedo: new Color(0.1, 0.1, 0.9), roughness: 0.6, useEnvironmentMap: false));
        MaterialRegistry::register('leaf', new Material(albedo: new Color(0.1, 0.8, 0.1), roughness: 0.8, useEnvironmentMap: false, foliageWind: true, shadowDapple: 0.4));
        $this->renderer = new VioRenderer3D($ctx, self::SIZE, self::SIZE);
        $this->renderer->applySettings(new GraphicsSettings(
            shadowQuality: ShadowQuality::High,
            ambientOcclusion: ScreenSpaceAO::Off,
            antiAliasing: AntiAliasing::Off,
            bloom: false,
            pointShadowLights: 2,
        ));
    }

    protected function tearDown(): void
    {
        foreach ($this->env as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        PerfProfiler::reset();
        MaterialRegistry::clear();
        MeshRegistry::clear();
        if ($this->ctx !== null) {
            vio_destroy($this->ctx);
            $this->ctx = null;
        }
    }

    /** @param array<string, string> $set switch => value; every other switch is left unset */
    private function render(RenderCommandList $list, array $set = []): string
    {
        foreach (self::SWITCHES as $name) {
            putenv($name);
        }
        foreach ($set as $name => $value) {
            putenv($name . '=' . $value);
        }

        return $this->renderer->renderToImage($list, self::SIZE, self::SIZE, new Color(0.0, 0.0, 0.0));
    }

    /** @param bool $movers every other run box carries last frame's matrix (motion vectors) */
    private function scene(float $slabX = -2.0, bool $movers = false): RenderCommandList
    {
        $list = new RenderCommandList();
        $list->add(new SetCamera(
            Mat4::lookAt(new Vec3(0.0, 9.0, 10.0), new Vec3(0.0, 0.0, 0.0), new Vec3(0.0, 1.0, 0.0)),
            Mat4::perspective(deg2rad(60.0), 1.0, 0.1, 80.0),
        ));
        $list->add(new SetAmbientLight(new Color(0.2, 0.2, 0.25), 0.3));
        $list->add(new SetDirectionalLight(new Vec3(-0.4, -1.0, -0.3), new Color(1.0, 0.95, 0.9), 2.0));
        $list->add(new AddPointLight(new Vec3(-4.0, 3.0, -2.0), Color::white(), 4.0, 10.0, true, 0));
        $list->add(new AddPointLight(new Vec3(4.0, 3.0, 2.0), Color::white(), 4.0, 10.0, true, 0));
        $list->add(new DrawMesh('floor', 'white', Mat4::translation(0.0, -0.05, 0.0)));
        // One run of six single meshes (every other one out of the G-buffer), a second mesh in the same material, two more materials.
        for ($i = 0; $i < 6; $i++) {
            $previous = $movers && $i % 3 !== 0 ? Mat4::translation(-4.0 + $i * 1.4 - 0.2, 0.5, 0.0) : null;
            $list->add(new DrawMesh('box', 'red', Mat4::translation(-4.0 + $i * 1.4, 0.5, 0.0), $i % 2 === 0, $previous));
        }
        $list->add(new DrawMesh('slab', 'red', Mat4::translation($slabX, 2.0, -1.0)));
        $list->add(new DrawMesh('slab', 'red', Mat4::translation($slabX + 2.0, 2.0, -1.0)));
        $list->add(new DrawMesh('box', 'blue', Mat4::translation(1.0, 0.6, 2.0)->multiply(Mat4::scaling(1.0, 1.2, 0.7))));
        $list->add(new DrawMesh('box', 'leaf', Mat4::translation(-2.5, 0.5, 2.5)));
        $list->add(new DrawMesh('box', 'leaf', Mat4::translation(2.5, 0.5, -2.5)));
        // Two batches of one mesh and material (a run of instanced draws).
        $list->add(new DrawMeshInstanced('box', 'blue', [Mat4::translation(-3.0, 0.4, 3.0), Mat4::translation(-2.0, 0.4, 3.0)], true, staticKey: 'cell-a|box|blue'));
        $list->add(new DrawMeshInstanced('box', 'blue', [Mat4::translation(3.0, 0.4, 3.0), Mat4::translation(4.0, 0.4, 3.0)], true, staticKey: 'cell-b|box|blue'));

        return $list;
    }

    private static function lit(string $image): int
    {
        $n = 0;
        for ($i = 0; $i < strlen($image); $i += 4) {
            if (ord($image[$i]) + ord($image[$i + 1]) + ord($image[$i + 2]) > 30) {
                $n++;
            }
        }

        return $n;
    }

    /**
     * The pictures of one fixed run of frames on a renderer of its own: an unchanged scene for three frames, then the
     * same with a slab moved. The image of a frame depends on the frames before it (shadow caches, temporal state),
     * so only the same frame of two runs is comparable.
     *
     * @param array<string, string> $set
     * @return list<string> md5 per frame
     */
    private function sequence(array $set, bool $temporal = false): array
    {
        $this->renderer = new VioRenderer3D($this->ctx ?? throw new \LogicException('no context'), self::SIZE, self::SIZE);
        // The temporal variant runs the MRT scene target with motion vectors: the G-buffer flag and the previous
        // matrices are part of the short body's guards.
        $this->renderer->applySettings(new GraphicsSettings(
            shadowQuality: $temporal ? ShadowQuality::Off : ShadowQuality::High,
            ambientOcclusion: ScreenSpaceAO::Off,
            antiAliasing: $temporal ? AntiAliasing::Taa : AntiAliasing::Off,
            bloom: false,
            pointShadowLights: 2,
        ));
        $frames = [];
        foreach ([-2.0, -2.0, -2.0, -3.0, -3.0, -3.0] as $slabX) {
            $image = $this->render($this->scene($slabX, $temporal), $set);
            self::assertGreaterThan(500, self::lit($image), 'the scene is on screen');
            $frames[] = md5($image);
        }
        if ($temporal) {
            self::assertTrue($this->renderer->writesMotionVectors(), 'the temporal variant builds motion vectors');
        }

        return $frames;
    }

    public function testEverySwitchAtZeroRendersTheBytesOfTheDefaultPath(): void
    {
        $default = $this->sequence([]);
        self::assertNotSame($default[2], $default[3], 'the moved slab changes the picture');

        foreach (self::SWITCHES as $name) {
            self::assertSame($default, $this->sequence([$name => '0']), "{$name}=0");
        }
        self::assertSame($default, $this->sequence(array_fill_keys(self::SWITCHES, '0')), 'all switches at 0');
        self::assertSame($default, $this->sequence([]), 'and back on');
    }

    public function testTheTemporalPathWithMoversRendersTheSameBytesWithAndWithoutTheShortBodies(): void
    {
        $default = $this->sequence([], true);
        foreach (self::SWITCHES as $name) {
            self::assertSame($default, $this->sequence([$name => '0'], true), "{$name}=0 (TAA, MRT, movers)");
        }
        self::assertSame($default, $this->sequence(array_fill_keys(self::SWITCHES, '0'), true), 'all switches at 0 (TAA)');
    }

    public function testTheRunCountersShowTheShortBodiesAndTheSwitchesTurnThemOff(): void
    {
        putenv('PHPOLYGON_PROFILE=1');
        PerfProfiler::reset();
        $this->render($this->scene());
        $on = PerfProfiler::snapshot();
        $count = static fn (array $snap, string $name): int => (int) round(($snap['render3d.count.opaque.' . $name]['totalNs'] ?? 0) / 1_000_000);

        self::assertGreaterThan(0, $count($on, 'mesh_lean'), 'draws after the first of a run take the short body');
        self::assertGreaterThan(0, $count($on, 'runs'));
        self::assertGreaterThan(0, $count($on, 'mesh_full'));
        self::assertGreaterThan(0, $count($on, 'matrix_miss'));
        self::assertArrayHasKey('render3d.submit.opaque.step.matrix', $on);
        self::assertArrayHasKey('render3d.shadow.collect.sun', $on);

        PerfProfiler::reset();
        $this->render($this->scene(), ['PHPOLYGON_PERF_RUN_HOIST' => '0']);
        $off = PerfProfiler::snapshot();
        self::assertSame(0, $count($off, 'mesh_lean'));
        self::assertSame(0, $count($off, 'instanced_lean'));
        self::assertGreaterThan($count($on, 'mesh_full'), $count($off, 'mesh_full'), 'without the hoist every single draw takes the full path');
    }

    public function testARunStartsOnlyWhereTheNextSortedDrawContinuesIt(): void
    {
        putenv('PHPOLYGON_PROFILE=1');
        PerfProfiler::reset();
        $list = new RenderCommandList();
        $list->add(new SetCamera(
            Mat4::lookAt(new Vec3(0.0, 9.0, 10.0), new Vec3(0.0, 0.0, 0.0), new Vec3(0.0, 1.0, 0.0)),
            Mat4::perspective(deg2rad(60.0), 1.0, 0.1, 80.0),
        ));
        $list->add(new SetAmbientLight(new Color(0.2, 0.2, 0.25), 0.3));
        // Every draw has a material + mesh pair of its own: no draw continues another.
        $list->add(new DrawMesh('floor', 'white', Mat4::translation(0.0, -0.05, 0.0)));
        $list->add(new DrawMesh('box', 'red', Mat4::translation(-2.0, 0.5, 0.0)));
        $list->add(new DrawMesh('slab', 'blue', Mat4::translation(2.0, 0.5, 0.0)));
        $this->render($list);
        $snap = PerfProfiler::snapshot();
        $count = static fn (array $snap, string $name): int => (int) round(($snap['render3d.count.opaque.' . $name]['totalNs'] ?? 0) / 1_000_000);

        self::assertSame(0, $count($snap, 'runs'), 'a lone draw sets up no run');
        self::assertSame(3, $count($snap, 'mesh_full'));
        self::assertSame(0, $count($snap, 'mesh_lean'));

        PerfProfiler::reset();
        $this->render($this->scene());
        $snap = PerfProfiler::snapshot();
        self::assertGreaterThan(0, $count($snap, 'runs'), 'the run of six boxes still starts one');
        self::assertGreaterThan(0, $count($snap, 'mesh_lean'));
    }

    public function testTheSortedOrderOfAnUnchangedKeySequenceIsTakenFromTheCache(): void
    {
        putenv('PHPOLYGON_PROFILE=1');
        $hits = static function (array $snap): int {
            return (int) round(($snap['render3d.count.opaque.order_cache_hit']['totalNs'] ?? 0) / 1_000_000);
        };
        PerfProfiler::reset();
        $this->render($this->scene());
        self::assertSame(0, $hits(PerfProfiler::snapshot()), 'the first frame sorts');
        PerfProfiler::reset();
        $this->render($this->scene(-3.0));
        self::assertSame(1, $hits(PerfProfiler::snapshot()), 'the second frame lists the same keys (a slab moved)');

        PerfProfiler::reset();
        $this->render($this->scene(), ['PHPOLYGON_PERF_ORDER_CACHE' => '0']);
        self::assertSame(0, $hits(PerfProfiler::snapshot()), 'the switch at 0 sorts every frame');
    }

    public function testASecondIdenticalFrameTakesTheTokensOfThePointLightsFromTheCache(): void
    {
        putenv('PHPOLYGON_PROFILE=1');
        PerfProfiler::reset();
        $list = $this->scene();
        $this->render($list);
        $this->render($list);
        $stats = $this->renderer->pointShadowStats();
        if ($stats['lights'] < 2) {
            $this->markTestSkipped('no multi-cube point shadows on this backend');
        }
        $snap = PerfProfiler::snapshot();
        $hits = (int) round(($snap['render3d.count.point_tokens_cached']['totalNs'] ?? 0) / 1_000_000);

        self::assertSame(2, $stats['reused'], 'the cubes of an unchanged frame are kept');
        self::assertGreaterThanOrEqual(2, $hits, 'and their tokens come from the cache');

        PerfProfiler::reset();
        $this->render($list, ['PHPOLYGON_PERF_POINT_FRAME' => '0']);
        $off = PerfProfiler::snapshot();
        self::assertSame(0, (int) round(($off['render3d.count.point_tokens_cached']['totalNs'] ?? 0) / 1_000_000));
    }

    public function testBatchedSubmitNeedsTheCapabilityAndTheGateAtZeroTrustsTheFunctions(): void
    {
        $info = vio_backend_info($this->ctx ?? throw new \LogicException('no context'));
        $honours = is_array($info) && (($info['caps']['submit_batch_instances'] ?? false) === true);
        $functions = function_exists('vio_instance_buffer') && function_exists('vio_submit_batch');
        $read = new \ReflectionProperty(VioRenderer3D::class, 'batchedSubmit');

        $this->renderer->setBatchedSubmit(true);
        self::assertSame($functions && $honours, $read->getValue($this->renderer));

        putenv('PHPOLYGON_PERF_BATCH_GATE=0');
        try {
            $this->renderer->setBatchedSubmit(true);
            self::assertSame($functions, $read->getValue($this->renderer));
        } finally {
            putenv('PHPOLYGON_PERF_BATCH_GATE');
        }
        $this->renderer->setBatchedSubmit(false);
        self::assertFalse($read->getValue($this->renderer));
    }
}