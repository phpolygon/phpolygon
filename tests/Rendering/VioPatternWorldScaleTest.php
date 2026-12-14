<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Mat4;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\SetAmbientLight;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\Command\SetDirectionalLight;
use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\NormalPattern;
use PHPolygon\Rendering\Quality\AntiAliasing;
use PHPolygon\Rendering\Quality\ShadowQuality;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\VioRenderer3D;
use PHPolygon\Math\Vec3;

/**
 * Material::$patternWorldScale: a procedural pattern keeps its size on a scaled unit mesh,
 * because it is read from the world position instead of the mesh UV.
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioPatternWorldScaleTest extends TestCase
{
    private const W = 128;
    private const H = 96;
    private ?\VioContext $ctx = null;

    protected function setUp(): void
    {
        $ctx = VioTestContext::create(self::W, self::H, ['shader_model' => 6, 'shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache']);
        if ($ctx === null) {
            $this->markTestSkipped('vio_create(headless) unavailable');
        }
        $this->ctx = $ctx;
        MeshRegistry::clear();
        MaterialRegistry::clear();
        MeshRegistry::register('unit', BoxMesh::generate(1.0, 1.0, 1.0));
        $brick = new Material(albedo: new Color(0.7, 0.35, 0.25), roughness: 0.9, useEnvironmentMap: false, normalPattern: NormalPattern::BRICKS, normalIntensity: 1.5, cavity: 1.0);
        MaterialRegistry::register('mesh_uv', $brick);
        MaterialRegistry::register('world_uv', $brick->withPatternWorldScale(1.0, 2.0));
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

    public function testCopiesKeepTheWorldScale(): void
    {
        $m = (new Material(albedo: new Color(1.0, 1.0, 1.0)))->withPatternWorldScale(1.5);
        self::assertSame([1.5, 1.5], $m->patternWorldScale);
        self::assertSame([1.5, 1.5], $m->withWeathering(0.2)->patternWorldScale);
    }

    public function testAWiderWallKeepsTheSameBricks(): void
    {
        $narrow = $this->render('world_uv', 8.0);
        $wide = $this->render('world_uv', 24.0);
        self::assertLessThan(0.01, $this->differing($narrow, $wide), 'the bricks stay where the world puts them');
    }

    public function testMeshUvsStretchTheBricksWithTheWall(): void
    {
        self::assertGreaterThan(0.05, $this->differing($this->render('mesh_uv', 8.0), $this->render('mesh_uv', 24.0)));
    }

    public function testAYawedWallKeepsTheBrickSize(): void
    {
        // Wall, light and camera turned together about the world origin: the same picture, or the projection
        // depends on how the wall stands to the world axes.
        self::assertLessThan(0.01, $this->differing($this->render('world_uv', 8.0), $this->render('world_uv', 8.0, 0.6)));
    }

    /** The middle of a wall of $width x 6 m, seen head on from 4 m; the whole setup turned by $yaw. */
    private function render(string $material, float $width, float $yaw = 0.0): string
    {
        self::assertNotNull($this->ctx);
        $settings = new GraphicsSettings(shadowQuality: ShadowQuality::Off, bloom: false, hdr: false, antiAliasing: AntiAliasing::Off);
        $renderer = new VioRenderer3D($this->ctx, self::W, self::H);
        $renderer->applySettings($settings);
        $list = new RenderCommandList();
        $turn = Mat4::rotationY($yaw);
        $list->add(new SetCamera(Mat4::rotationY(-$yaw), Mat4::perspective(deg2rad(60.0), self::W / self::H, 0.1, 50.0)));
        $list->add(new SetAmbientLight(new Color(1.0, 1.0, 1.0), 0.5));
        $list->add(new SetDirectionalLight($turn->transformDirection(new Vec3(-0.4, -0.7, -0.6)), new Color(1.0, 1.0, 1.0), 0.8));
        $list->add(new DrawMesh('unit', $material, $turn->multiply(Mat4::translation(0.0, 0.0, -4.0))->multiply(Mat4::scaling($width, 6.0, 0.2))));
        $renderer->renderToImage($list, self::W, self::H, new Color(0.0, 0.0, 0.0));

        return $renderer->renderToImage($list, self::W, self::H, new Color(0.0, 0.0, 0.0));
    }

    /** Share of colour channels that differ by more than 6 of 255. */
    private function differing(string $a, string $b): float
    {
        self::assertSame(strlen($a), strlen($b));
        $off = 0;
        for ($i = 0, $n = strlen($a); $i < $n; $i++) {
            if (($i & 3) !== 3 && abs(ord($a[$i]) - ord($b[$i])) > 6) {
                $off++;
            }
        }

        return $off / (self::W * self::H * 3);
    }
}
