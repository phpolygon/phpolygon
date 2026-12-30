<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use PHPolygon\Component\InteriorVolume;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Geometry\MetricMesh;
use PHPolygon\Geometry\RoundMesh;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\SetAmbientLight;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\Command\SetDirectionalLight;
use PHPolygon\Rendering\Command\SetShaderParameter;
use PHPolygon\Rendering\Command\SetSky;
use PHPolygon\Rendering\Command\SetSkyAmbient;
use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\Quality\AntiAliasing;
use PHPolygon\Rendering\Quality\ScreenSpaceAO;
use PHPolygon\Rendering\Quality\ShaderQuality;
use PHPolygon\Rendering\Quality\ShadowQuality;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\VioRenderer3D;
use PHPolygon\System\InteriorVolumeSystem;

/**
 * InteriorVolume::$blocksSky: inside such a volume a surface gets no sky ambient and no sky reflection, and the sun's
 * shadow no longer dims its ambient, so what the sky and the sun do outside cannot change how the room looks.
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioInteriorSkyBlockTest extends TestCase
{
    private const SIZE = 128;

    private ?\VioContext $ctx = null;

    protected function setUp(): void
    {
        $ctx = VioTestContext::create(self::SIZE, self::SIZE, ['shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache']);
        if ($ctx === null) {
            $this->markTestSkipped('vio_create(headless) unavailable');
        }
        if (!vio_supports_feature($ctx, VIO_FEATURE_3D_PIPELINE)) {
            vio_destroy($ctx);
            $this->markTestSkipped('backend has no 3D pipeline');
        }
        $this->ctx = $ctx;
        MeshRegistry::clear();
        MaterialRegistry::clear();
        MeshRegistry::register('ball', RoundMesh::sphere(0.45, 16, 24));
        MeshRegistry::register('wall', MetricMesh::box(20.0, 20.0, 0.2));
        MeshRegistry::register('floor', MetricMesh::box(20.0, 0.2, 20.0));
        MeshRegistry::register('pane', MetricMesh::box(1.0, 0.8, 0.05));
        MeshRegistry::register('roof', MetricMesh::box(3.0, 0.1, 3.0));
        MaterialRegistry::register('concrete', new Material(albedo: new Color(0.5, 0.5, 0.5), roughness: 0.85));
        MaterialRegistry::register('polished', new Material(albedo: new Color(0.9, 0.9, 0.9), roughness: 0.1, metallic: 1.0));
        MaterialRegistry::register('brushed', new Material(albedo: new Color(0.8, 0.6, 0.4), roughness: 0.6, metallic: 1.0));
        MaterialRegistry::register('figure', new Material(albedo: new Color(0.6, 0.45, 0.35), roughness: 0.6, rimLight: 1.0));
        MaterialRegistry::register('paint', new Material(albedo: new Color(0.6, 0.1, 0.1), roughness: 0.4, clearcoat: 1.0));
        MaterialRegistry::register('glass', new Material(albedo: new Color(0.2, 0.3, 0.3), roughness: 0.05, alpha: 0.4, glass: 1.0, glassReflection: 1.0));
    }

    protected function tearDown(): void
    {
        putenv('PHPOLYGON_VIO_MRT');
        putenv('PHPOLYGON_SSAO');
        MaterialRegistry::clear();
        MeshRegistry::clear();
        if ($this->ctx !== null) {
            vio_destroy($this->ctx);
            $this->ctx = null;
        }
    }

    /** @return iterable<string, array{ShaderQuality, bool}> */
    public static function programs(): iterable
    {
        yield 'full forward' => [ShaderQuality::Full, false];
        yield 'full mrt' => [ShaderQuality::Full, true];
        yield 'lite forward' => [ShaderQuality::Lite, false];
        yield 'lite mrt' => [ShaderQuality::Lite, true];
    }

    #[DataProvider('programs')]
    public function testARoomThatBlocksTheSkyDoesNotChangeWithSkyAndSun(ShaderQuality $quality, bool $mrt): void
    {
        $this->path($mrt);
        $night = $this->room($quality, strength: 1.0, blocksSky: true, day: false);

        self::assertLessThanOrEqual(1, self::maxDifference($night, $this->room($quality, 1.0, true, day: true)), 'day sky and sun');
        self::assertLessThanOrEqual(1, self::maxDifference($night, $this->room($quality, 1.0, true, day: true, skyAmbient: new SetSkyAmbient())), 'sky ambient');
        self::assertLessThanOrEqual(1, self::maxDifference($night, $this->room($quality, 1.0, true, day: true, skyAmbient: new SetSkyAmbient(fromCubemap: true))), 'sky cube ambient');
    }

    #[DataProvider('programs')]
    public function testWithoutTheOptionSkyAmbientStillReachesInside(ShaderQuality $quality, bool $mrt): void
    {
        $this->path($mrt);
        $night = $this->room($quality, 1.0, false, day: false);
        $day = $this->room($quality, 1.0, false, day: true, skyAmbient: new SetSkyAmbient());

        self::assertGreaterThan(10, self::maxDifference($night, $day), 'the default keeps the old behaviour');
    }

    public function testTheRoomStillReflectsItsOwnAmbient(): void
    {
        $this->path(false);
        // The polished ball in the middle: a metal has no diffuse term, so this is all reflection.
        $centre = self::SIZE >> 1;
        $dim = self::red($this->room(ShaderQuality::Full, 1.0, true, day: true), $centre, $centre);
        $lit = self::red($this->room(ShaderQuality::Full, 1.0, true, day: true, ambient: 0.6), $centre, $centre);

        self::assertGreaterThan(8.0, $dim, 'a metal indoors is not black');
        self::assertGreaterThan($dim + 20.0, $lit, "it follows the room's ambient, not the sky ({$dim} -> {$lit})");
    }

    public function testTheEdgeOfTheVolumeIsASmoothRamp(): void
    {
        $this->path(false);
        $outside = $this->strip(strength: 0.0);
        $blocked = $this->strip(strength: 1.0);

        $inside = $this->strip(1.0, edgeX: 10.0);
        $span = $outside[0] - $inside[0];
        self::assertGreaterThan(30.0, $span, "the sky reflection is clearly visible outdoors ({$span})");
        self::assertEqualsWithDelta($outside[self::SIZE - 8], $blocked[self::SIZE - 8], 1.0, 'outdoors is untouched');
        self::assertEqualsWithDelta($inside[8], $blocked[8], 1.0, 'the inside end is that of a room around everything');
        self::assertEqualsWithDelta($inside[8], $this->strip(1.0, edgeX: 10.0, skyLevel: 0.02)[8], 1.0, 'and does not follow the sky');

        for ($x = 1; $x < self::SIZE; $x++) {
            $step = $blocked[$x] - $blocked[$x - 1];
            self::assertGreaterThanOrEqual(-1.0, $step, "no dip at column {$x}");
            // 0.5 m are 32 columns here; a smoothstep's steepest column carries 1.5 / 32 of the span.
            self::assertLessThanOrEqual($span * 0.08 + 1.0, $step, "no jump at column {$x}");
        }
    }

    private function path(bool $mrt): void
    {
        self::assertNotNull($this->ctx);
        if ($mrt && (vio_backend_name($this->ctx) === 'opengl' || !defined('VIO_FEATURE_MRT') || !vio_supports_feature($this->ctx, VIO_FEATURE_MRT))) {
            $this->markTestSkipped('backend has no MRT scene path');
        }
        putenv('PHPOLYGON_VIO_MRT=' . ($mrt ? '1' : '0'));
        putenv('PHPOLYGON_SSAO=1');
    }

    /** A room seen from inside: floor, back wall, balls, a pane and a slab that shades a part of it from the sun. */
    private function room(ShaderQuality $quality, float $strength, bool $blocksSky, bool $day, ?SetSkyAmbient $skyAmbient = null, float $ambient = 0.15): string
    {
        $list = new RenderCommandList();
        $list->add(new SetCamera(
            Mat4::lookAt(new Vec3(0.0, 0.8, 4.0), new Vec3(0.0, 0.0, 0.0), new Vec3(0.0, 1.0, 0.0)),
            Mat4::perspective(deg2rad(45.0), 1.0, 0.1, 50.0),
        ));
        $this->volume($list, new Vec3(0.0, 2.0, 0.0), new Vec3(30.0, 30.0, 30.0), $strength, $blocksSky);
        $this->light($list, $day, $ambient);
        if ($skyAmbient !== null) {
            $list->add($skyAmbient);
        }
        $list->add(new DrawMesh('floor', 'concrete', Mat4::translation(0.0, -1.1, 0.0)));
        $list->add(new DrawMesh('wall', 'concrete', Mat4::translation(0.0, 0.0, -2.0)));
        $list->add(new DrawMesh('roof', 'concrete', Mat4::translation(-1.5, 2.2, -0.5)));
        $list->add(new DrawMesh('ball', 'polished', Mat4::identity()));
        $list->add(new DrawMesh('ball', 'brushed', Mat4::translation(-1.1, -0.4, 0.0)));
        $list->add(new DrawMesh('ball', 'paint', Mat4::translation(1.1, -0.4, 0.0)));
        $list->add(new DrawMesh('pane', 'glass', Mat4::translation(0.8, 0.6, 0.5)));
        $list->add(new DrawMesh('ball', 'figure', Mat4::translation(-0.9, 0.7, 0.0)));

        return $this->draw($list, $quality);
    }

    /**
     * A metal wall from x = -1 to 1 under a bright sky; the volume ends at x = $edgeX.
     *
     * @return list<float> red of the middle row, one per column
     */
    private function strip(float $strength, float $edgeX = 0.0, float $skyLevel = 0.85): array
    {
        $list = new RenderCommandList();
        $list->add(new SetCamera(
            Mat4::lookAt(new Vec3(0.0, 0.0, 10.0), new Vec3(0.0, 0.0, 0.0), new Vec3(0.0, 1.0, 0.0)),
            Mat4::orthographic(-1.0, 1.0, -1.0, 1.0, 1.0, 20.0),
        ));
        $this->volume($list, new Vec3($edgeX - 20.0, 0.0, 0.0), new Vec3(20.0, 20.0, 20.0), $strength, true);
        $sky = new Color($skyLevel, $skyLevel, $skyLevel);
        $list->add(new SetSky(new Vec3(0.0, 1.0, 0.0), Color::black(), 0.0, $sky, $sky, $sky));
        $list->add(new SetAmbientLight(new Color(1.0, 1.0, 1.0), 0.05));
        $list->add(new DrawMesh('wall', 'polished', Mat4::translation(0.0, 0.0, -0.1)));
        $image = $this->draw($list, ShaderQuality::Full);

        return self::row($image);
    }

    private function volume(RenderCommandList $list, Vec3 $centre, Vec3 $half, float $strength, bool $blocksSky): void
    {
        $world = new World();
        $world->createEntity()->attach(new Transform3D($centre))->attach(new InteriorVolume($half, $strength, $blocksSky));
        foreach (InteriorVolumeSystem::uniforms($world, new Vec3(0.0, 0.0, 4.0)) as $name => $value) {
            $list->add(new SetShaderParameter($name, $value));
        }
    }

    private function light(RenderCommandList $list, bool $day, float $ambient): void
    {
        $sunDir = new Vec3(0.3, -1.0, -0.4);
        $dark = new Color(0.02, 0.02, 0.03);
        $list->add(new SetSky(
            new Vec3(-0.3, 1.0, 0.4), new Color(1.0, 0.95, 0.85), $day ? 1.0 : 0.0,
            $day ? new Color(0.4, 0.55, 0.8) : $dark, $day ? new Color(0.8, 0.82, 0.85) : $dark, $day ? new Color(0.3, 0.3, 0.3) : $dark,
        ));
        $list->add(new SetAmbientLight(new Color(1.0, 1.0, 1.0), $ambient));
        if ($day) {
            $list->add(new SetDirectionalLight($sunDir, new Color(1.0, 0.95, 0.85), 2.0));
        }
    }

    private function draw(RenderCommandList $list, ShaderQuality $quality): string
    {
        self::assertNotNull($this->ctx);
        $renderer = new VioRenderer3D($this->ctx, self::SIZE, self::SIZE);
        $renderer->applySettings(new GraphicsSettings(
            shadowQuality: ShadowQuality::Medium,
            ambientOcclusion: ScreenSpaceAO::Medium,
            antiAliasing: AntiAliasing::Off,
            bloom: false,
            shaderQuality: $quality,
        ));

        return $renderer->renderToImage($list, self::SIZE, self::SIZE);
    }

    private static function red(string $image, int $x, int $y): float
    {
        return (float) ord($image[($y * self::SIZE + $x) * 4]);
    }

    /** @return list<float> */
    private static function row(string $image): array
    {
        $row = [];
        for ($x = 0; $x < self::SIZE; $x++) {
            $row[] = self::red($image, $x, self::SIZE >> 1);
        }

        return $row;
    }

    private static function maxDifference(string $a, string $b): int
    {
        $max = 0;
        for ($i = 0, $n = strlen($a); $i < $n; $i++) {
            $max = max($max, abs(ord($a[$i]) - ord($b[$i])));
        }

        return $max;
    }
}
