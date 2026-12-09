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
use PHPolygon\Rendering\VioTextureManager;
use PHPolygon\Runtime\PerfProfiler;

/**
 * The CPU submit switches that matter with the game's hardware paths on (mesh shaders, depth prepass, occlusion
 * culling, bindless materials): PHPOLYGON_PERF_BINDLESS_RUNS lets a run of one material keep its textures under the
 * bindless table (so the short bodies of the run hoist can fire there), PHPOLYGON_PERF_MESHLET_HOIST does the same
 * for the mesh-shader path. Neither changes what is drawn: the bytes of every frame match with the switch at 0.
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioMeshletSubmitTest extends TestCase
{
    private const W = 128;
    private const H = 96;
    private const SWITCHES = ['PHPOLYGON_PERF_BINDLESS_RUNS', 'PHPOLYGON_PERF_MESHLET_HOIST'];

    private ?\VioContext $ctx = null;
    /** @var array<string, string|false> */
    private array $env = [];

    protected function setUp(): void
    {
        $ctx = VioTestContext::create(self::W, self::H, ['shader_model' => 6, 'headless_hardware' => true, 'shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache']);
        if ($ctx === null) {
            $this->markTestSkipped('vio_create(headless) unavailable');
        }
        if (!defined('VIO_FEATURE_MESH_SHADER') || !vio_supports_feature($ctx, VIO_FEATURE_MESH_SHADER)
            || !defined('VIO_FEATURE_BINDLESS') || !vio_supports_feature($ctx, VIO_FEATURE_BINDLESS)) {
            vio_destroy($ctx);
            $this->markTestSkipped('no mesh shaders or bindless textures on this device');
        }
        $this->ctx = $ctx;
        foreach ([...self::SWITCHES, 'PHPOLYGON_PROFILE'] as $name) {
            $this->env[$name] = getenv($name);
        }
        MeshRegistry::clear();
        MaterialRegistry::clear();
        MeshRegistry::register('floor', BoxMesh::generate(40.0, 0.1, 40.0));
        MeshRegistry::register('box', BoxMesh::generate(1.0, 1.0, 1.0));
        MeshRegistry::register('ball', SphereMesh::generate(0.45, 16, 24));
        MaterialRegistry::register('white', new Material(albedo: new Color(0.9, 0.9, 0.9), roughness: 1.0, useEnvironmentMap: false));
        MaterialRegistry::register('tiles', new Material(albedo: new Color(1.0, 1.0, 1.0), albedoTexture: 'blue', normalTexture: 'bump', roughness: 0.6, useEnvironmentMap: false));
        MaterialRegistry::register('pattern', new Material(albedo: new Color(1.0, 1.0, 1.0), albedoTexture: 'checker', roughness: 0.6, useEnvironmentMap: false));
        MaterialRegistry::register('plain', new Material(albedo: new Color(0.8, 0.2, 0.2), roughness: 0.6, useEnvironmentMap: false));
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

    private function renderer(): VioRenderer3D
    {
        self::assertNotNull($this->ctx);
        $settings = new GraphicsSettings(
            shadowQuality: ShadowQuality::Off,
            ambientOcclusion: ScreenSpaceAO::Off,
            antiAliasing: AntiAliasing::Off,
            bloom: true,
            depthPrepass: true,
            meshShaders: true,
            occlusionCulling: true,
            bindlessMaterials: true,
        );
        $textures = new VioTextureManager($this->ctx);
        $textures->applySettings($settings);
        $textures->loadRgba('red', 8, 8, str_repeat("\xE0\x20\x20\xFF", 64));
        $textures->loadRgba('green', 8, 8, str_repeat("\x20\xE0\x20\xFF", 64));
        $textures->loadRgba('blue', 8, 8, str_repeat("\x20\x20\xE0\xFF", 64));
        $checker = '';
        $bump = '';
        for ($y = 0; $y < 16; $y++) {
            for ($x = 0; $x < 16; $x++) {
                $on = (intdiv($x, 4) + intdiv($y, 4)) & 1;
                $checker .= $on ? "\xF0\xF0\xF0\xFF" : "\x30\x30\x30\xFF";
                $bump .= $on ? "\xC0\x80\xFF\xFF" : "\x40\x80\xFF\xFF";
            }
        }
        $textures->loadRgba('checker', 16, 16, $checker);
        $textures->loadRgba('bump', 16, 16, $bump);
        $renderer = new VioRenderer3D($this->ctx, self::W, self::H);
        $renderer->setTextureManager($textures);
        $renderer->applySettings($settings);

        return $renderer;
    }

    /**
     * Single boxes in one material (a run of the short body), static batches of two meshes in textured materials, a
     * batch with textures of its own in a material the plain batches also use (the flag it leaves behind must not
     * leak into them) and a plain-coloured batch after a textured one.
     */
    private function scene(float $shift): RenderCommandList
    {
        $list = new RenderCommandList();
        $list->add(new SetCamera(
            Mat4::lookAt(new Vec3(0.0, 5.0, 9.0), new Vec3(0.0, 0.5, 0.0), new Vec3(0.0, 1.0, 0.0)),
            Mat4::perspective(deg2rad(60.0), self::W / self::H, 0.1, 80.0),
        ));
        $list->add(new SetAmbientLight(new Color(0.8, 0.85, 1.0), 0.5));
        $list->add(new SetDirectionalLight((new Vec3(-0.4, -1.0, -0.3))->normalize(), new Color(1.0, 0.95, 0.85), 1.6));
        $list->add(new DrawMesh('floor', 'white', Mat4::translation(0.0, -0.05, 0.0)));
        for ($i = 0; $i < 5; $i++) {
            $list->add(new DrawMesh('box', 'tiles', Mat4::translation(-4.0 + $i * 1.2 + $shift, 0.5, 2.0)));
        }
        $row = static function (float $z, float $x0, int $n): array {
            $m = [];
            for ($i = 0; $i < $n; $i++) {
                $m[] = Mat4::translation($x0 + $i * 1.1, 0.5, $z);
            }

            return $m;
        };
        $list->add(new DrawMeshInstanced('box', 'tiles', $row(0.0, -4.0, 4), true, staticKey: 'a|box|tiles'));
        $list->add(new DrawMeshInstanced('box', 'tiles', $row(-1.5, -4.0, 4), true, staticKey: 'b|box|tiles'));
        $list->add(new DrawMeshInstanced('ball', 'tiles', $row(-3.0, -4.0, 3), true, staticKey: 'c|ball|tiles'));
        $list->add(new DrawMeshInstanced('ball', 'tiles', $row(-4.5, -4.0, 3), false, albedoTextures: ['red', 'green', null]));
        $list->add(new DrawMeshInstanced('ball', 'pattern', $row(-6.0, -4.0, 3), true, staticKey: 'd|ball|pattern'));
        $list->add(new DrawMeshInstanced('box', 'plain', $row(-7.5, -4.0, 3), true, staticKey: 'e|box|plain'));

        return $list;
    }

    /**
     * Three frames of the scene (the last with the singles moved) on a renderer of its own.
     *
     * @param array<string, string> $set
     * @return array{0: list<string>, 1: array<string, mixed>, 2: int} md5 per frame, the profiler's snapshot of the first frame run, meshlet draws
     */
    private function sequence(array $set, bool $profile = false): array
    {
        foreach (self::SWITCHES as $name) {
            putenv($name);
        }
        foreach ($set as $name => $value) {
            putenv($name . '=' . $value);
        }
        putenv($profile ? 'PHPOLYGON_PROFILE=1' : 'PHPOLYGON_PROFILE');
        PerfProfiler::reset();
        $renderer = $this->renderer();
        $frames = [];
        $meshlets = 0;
        foreach ([0.0, 0.0, 0.5] as $shift) {
            $image = $renderer->renderToImage($this->scene($shift), self::W, self::H, new Color(0.1, 0.1, 0.15));
            self::assertGreaterThan(1500, self::lit($image), 'the scene is on screen');
            $frames[] = md5($image);
            $meshlets = $renderer->meshletDrawCount();
        }
        self::assertTrue($renderer->bindlessMaterialsActive(), 'the bindless table is on');
        self::assertGreaterThan(0, $meshlets, 'batches went through the mesh-shader path');

        return [$frames, PerfProfiler::snapshot(), $meshlets];
    }

    private static function lit(string $image): int
    {
        $n = 0;
        for ($i = 0; $i < strlen($image); $i += 4) {
            if (ord($image[$i]) + ord($image[$i + 1]) + ord($image[$i + 2]) > 120) {
                $n++;
            }
        }

        return $n;
    }

    /** @param array<string, mixed> $snap */
    private static function counter(array $snap, string $name): int
    {
        return (int) round(($snap['render3d.count.opaque.' . $name]['totalNs'] ?? 0) / 1_000_000);
    }

    public function testEverySwitchAtZeroRendersTheBytesOfTheDefaultPath(): void
    {
        [$default] = $this->sequence([]);
        self::assertNotSame($default[1], $default[2], 'the moved boxes change the picture');
        foreach (self::SWITCHES as $name) {
            [$off] = $this->sequence([$name => '0']);
            self::assertSame($default, $off, "{$name}=0");
        }
        [$allOff] = $this->sequence(array_fill_keys(self::SWITCHES, '0'));
        self::assertSame($default, $allOff, 'all switches at 0');
        [$again] = $this->sequence([]);
        self::assertSame($default, $again, 'and back on');
    }

    public function testBindlessRunsTakeTheShortBodiesAndTheSwitchTurnsThemOff(): void
    {
        [, $on] = $this->sequence([], true);
        self::assertGreaterThan(0, self::counter($on, 'mesh_lean'), 'draws after the first of a run take the short body under bindless');
        [, $off] = $this->sequence(['PHPOLYGON_PERF_BINDLESS_RUNS' => '0'], true);
        self::assertSame(0, self::counter($off, 'mesh_lean'));
        self::assertSame(0, self::counter($off, 'instanced_lean'));
    }

    public function testTheMeshletCountersShowTheHoistAndTheSwitchTurnsItOff(): void
    {
        [, $on] = $this->sequence([], true);
        self::assertGreaterThan(0, self::counter($on, 'meshlet_draws'));
        self::assertGreaterThan(0, self::counter($on, 'meshlet_eligible_hit'), 'the shading loop reuses the prepass answers');
        self::assertGreaterThan(0, self::counter($on, 'meshlet_texture_skip'), 'a run of one material keeps its textures');
        self::assertGreaterThan(0, self::counter($on, 'meshlet_bind_skip'), 'a run of one mesh keeps its buffers');
        self::assertGreaterThan(0, self::counter($on, 'meshlet_key_hit'), 'a static batch is hashed once');
        self::assertArrayHasKey('render3d.submit.opaque.step.meshlet.texture', $on);
        self::assertArrayHasKey('render3d.submit.opaque.part.prepass', $on);
        self::assertArrayHasKey('render3d.submit.opaque.unaccounted', $on);

        [, $off] = $this->sequence(['PHPOLYGON_PERF_MESHLET_HOIST' => '0'], true);
        foreach (['eligible_hit', 'texture_skip', 'bind_skip', 'key_hit'] as $name) {
            self::assertSame(0, self::counter($off, 'meshlet_' . $name), $name);
        }
        self::assertGreaterThan(0, self::counter($off, 'meshlet_draws'));
    }
}
