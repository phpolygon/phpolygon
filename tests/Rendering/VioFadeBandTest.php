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
use PHPolygon\Rendering\Quality\ShaderQuality;
use PHPolygon\Rendering\Quality\ShadowQuality;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\VioRenderer3D;

/**
 * The band fade ({@see Material::withFadeBand()}) against the single-range fades: three levels of one
 * floor, each rendered on its own, must share out its pixels - none twice, none left. Drawn on their
 * own because in one frame the depth test would hide a pixel covered twice.
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioFadeBandTest extends TestCase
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
        // A floor running away from the camera, about 4 to 31 m from it. A single sheet: behind a
        // dropped pixel of a solid its far side would show, at another distance and with another verdict.
        MeshRegistry::register('floor', PlaneMesh::generate(40.0, 28.0));
        MaterialRegistry::register('backdrop', new Material(albedo: new Color(0.0, 0.0, 0.0), emission: new Color(0.0, 0.8, 0.0), useEnvironmentMap: false));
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

    private function renderer(bool $prepass = false, bool $gbuffer = false, ShaderQuality $quality = ShaderQuality::Full): VioRenderer3D
    {
        self::assertNotNull($this->ctx);
        $renderer = new VioRenderer3D($this->ctx, self::SIZE, self::SIZE);
        $renderer->applySettings(new GraphicsSettings(
            shadowQuality: ShadowQuality::Off,
            ambientOcclusion: $gbuffer ? ScreenSpaceAO::Medium : ScreenSpaceAO::Off,
            antiAliasing: AntiAliasing::Off,
            bloom: false,
            depthPrepass: $prepass,
            shaderQuality: $quality,
        ));

        return $renderer;
    }

    private static function surface(): Material
    {
        return new Material(albedo: new Color(0.0, 0.0, 0.0), emission: new Color(0.9, 0.0, 0.9), useEnvironmentMap: false);
    }

    /** The floor in $material (null: nothing there), optionally with a second floor 1.5 m below. */
    private function frame(VioRenderer3D $renderer, ?Material $material, bool $instanced = false, bool $backdrop = false): string
    {
        $list = new RenderCommandList();
        $list->add(new SetCamera(
            Mat4::lookAt(new Vec3(0.0, 4.0, 0.0), new Vec3(0.0, 0.0, -11.0), new Vec3(0.0, 1.0, 0.0)),
            Mat4::perspective(1.0, 1.0, 0.1, 100.0),
        ));
        $list->add(new SetAmbientLight(new Color(1.0, 1.0, 1.0), 0.4));
        if ($backdrop) {
            $list->add(new DrawMesh('floor', 'backdrop', Mat4::translation(0.0, -1.5, -17.0)));
        }
        if ($material !== null) {
            MaterialRegistry::register('level', $material);
            $at = Mat4::translation(0.0, 0.0, -17.0);
            $list->add($instanced
                ? new DrawMeshInstanced('floor', 'level', [$at])
                : new DrawMesh('floor', 'level', $at));
        }

        return $renderer->renderToImage($list, self::SIZE, self::SIZE);
    }

    /** @return array<int, true> the pixels where $image differs from the empty frame */
    private static function covered(string $image, string $empty): array
    {
        $pixels = [];
        for ($p = 0; $p < self::SIZE * self::SIZE; $p++) {
            for ($c = 0; $c < 3; $c++) {
                if (abs(ord($image[$p * 4 + $c]) - ord($empty[$p * 4 + $c])) > 40) {
                    $pixels[$p] = true;
                    break;
                }
            }
        }

        return $pixels;
    }

    /**
     * @param array<int, true> $a
     * @param array<int, true> $b
     */
    private static function rowsSharedBy(array $a, array $b): int
    {
        $rows = static fn (array $pixels): array => array_unique(array_map(static fn (int $p): int => intdiv($p, self::SIZE), array_keys($pixels)));

        return count(array_intersect($rows($a), $rows($b)));
    }

    /** @return iterable<string, array{array{float, float, float, float}, bool, bool, ShaderQuality}> */
    public static function paths(): iterable
    {
        $apart = [7.0, 11.0, 15.0, 21.0];
        yield 'forward' => [$apart, false, false, ShaderQuality::Full];
        yield 'overlapping ranges' => [[7.0, 18.0, 10.0, 23.0], false, false, ShaderQuality::Full];
        yield 'instanced' => [$apart, true, false, ShaderQuality::Full];
        yield 'lite' => [$apart, false, false, ShaderQuality::Lite];
        yield 'mrt' => [$apart, false, true, ShaderQuality::Full];
    }

    /** @param array{float, float, float, float} $band */
    #[DataProvider('paths')]
    public function testThreeLevelsShareOutEveryPixel(array $band, bool $instanced, bool $mrt, ShaderQuality $quality): void
    {
        [$a, $b, $c, $d] = $band;
        $previous = getenv('PHPOLYGON_VIO_MRT');
        if ($mrt) {
            putenv('PHPOLYGON_VIO_MRT=1');
        }
        try {
            $renderer = $this->renderer(gbuffer: $mrt, quality: $quality);
            $empty = $this->frame($renderer, null);
            $whole = self::covered($this->frame($renderer, self::surface(), $instanced), $empty);
            $near = self::covered($this->frame($renderer, self::surface()->withFadeDistance($a, $b), $instanced), $empty);
            $middle = self::covered($this->frame($renderer, self::surface()->withFadeBand($a, $b, $c, $d), $instanced), $empty);
            $far = self::covered($this->frame($renderer, self::surface()->withFadeInDistance($c, $d), $instanced), $empty);
        } finally {
            putenv($previous === false ? 'PHPOLYGON_VIO_MRT' : 'PHPOLYGON_VIO_MRT=' . $previous);
        }
        if ($mrt && !$renderer->mrtActive()) {
            self::markTestSkipped('this backend does not take the MRT path for SSAO');
        }

        // Every level is there and both hand-overs are inside the view (rows holding pixels of both sides).
        self::assertGreaterThan(500, count($near));
        self::assertGreaterThan(500, count($middle));
        self::assertGreaterThan(500, count($far));
        self::assertGreaterThan(3, self::rowsSharedBy($near, $middle), 'the near hand-over is not dithered');
        self::assertGreaterThan(3, self::rowsSharedBy($middle, $far), 'the far hand-over is not dithered');

        self::assertCount(0, array_intersect_key($near, $middle), 'near and middle level draw the same pixel');
        self::assertCount(0, array_intersect_key($middle, $far), 'middle and far level draw the same pixel');
        self::assertCount(0, array_intersect_key($near, $far), 'near and far level draw the same pixel');
        self::assertCount(0, array_diff_key($whole, $near + $middle + $far), 'pixels no level draws');
        self::assertCount(0, array_diff_key($near + $middle + $far, $whole));
    }

    /**
     * The depth-only fade twin has to discard what the shading pass discards, in both ranges: where it
     * wrote depth for a dropped pixel, the floor below would be rejected and leave a hole.
     */
    public function testTheFadePrepassLeavesNoHolesInABand(): void
    {
        $band = self::surface()->withFadeBand(7.0, 11.0, 15.0, 21.0);
        $plain = $this->frame($this->renderer(prepass: true), $band, backdrop: true);
        $renderer = $this->renderer(prepass: true);
        $renderer->setFadePrepass(true);
        $twin = $this->frame($renderer, $band, backdrop: true);

        $differing = 0;
        for ($i = 0; $i < strlen($plain); $i++) {
            $differing += abs(ord($plain[$i]) - ord($twin[$i])) > 2 ? 1 : 0;
        }
        self::assertSame(0, $differing, 'the fade prepass image differs from the plain one');
        self::assertNotSame([], preg_grep('/#pzf$/', array_column($renderer->shaderCompileTimings(), 0)), 'the depth-only fade twin was used');
    }
}
