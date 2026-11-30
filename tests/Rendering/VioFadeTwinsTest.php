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
use PHPolygon\Rendering\Command\SetAmbientLight;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\Command\SetDirectionalLight;
use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\ProcModeShaderRegistry;
use PHPolygon\Rendering\Quality\AntiAliasing;
use PHPolygon\Rendering\Quality\ScreenSpaceAO;
use PHPolygon\Rendering\Quality\ShaderQuality;
use PHPolygon\Rendering\Quality\ShadowQuality;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\VioRenderer3D;

/**
 * The fade twins: the cut-out program of every registered material warmed ahead of the first faded
 * material ({@see VioRenderer3D::setWarmCutoutTwins()}), and distance-faded materials in the depth
 * prepass ({@see VioRenderer3D::setFadePrepass()}). Which adapter ran is the machine's: a software
 * adapter proves the sequence and the image, not the cost.
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioFadeTwinsTest extends TestCase
{
    private const SIZE = 64;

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
        MeshRegistry::register('box', BoxMesh::generate(1.5, 1.5, 1.5));
        MeshRegistry::register('wall', BoxMesh::generate(8.0, 8.0, 0.2));
        MaterialRegistry::register('base', new Material(albedo: new Color(0.1, 0.6, 0.9), roughness: 0.5, useEnvironmentMap: false));
        // Fades out between 3 and 9 m from the camera: the boxes below stand at about 6 m, mid-dither.
        MaterialRegistry::register('faded', (new Material(albedo: new Color(0.8, 0.2, 0.1), roughness: 0.6, useEnvironmentMap: false))->withFadeDistance(3.0, 9.0));
        MaterialRegistry::register('fading_in', (new Material(albedo: new Color(0.2, 0.8, 0.2), roughness: 0.6, useEnvironmentMap: false))->withFadeInDistance(3.0, 9.0));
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

    private function renderer(bool $prepass, bool $gbuffer = false, ShaderQuality $quality = ShaderQuality::Full): VioRenderer3D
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

    private function frame(VioRenderer3D $renderer): string
    {
        $list = new RenderCommandList();
        $list->add(new SetCamera(
            Mat4::lookAt(new Vec3(0.0, 1.0, 6.0), new Vec3(0.0, 0.0, 0.0), new Vec3(0.0, 1.0, 0.0)),
            Mat4::perspective(1.0, 1.0, 0.1, 50.0),
        ));
        $list->add(new SetAmbientLight(new Color(1.0, 1.0, 1.0), 0.4));
        $list->add(new SetDirectionalLight(new Vec3(-0.4, -1.0, -0.3), new Color(1.0, 1.0, 1.0), 1.0));
        $list->add(new DrawMesh('wall', 'base', Mat4::translation(0.0, 0.0, -3.0)));
        $list->add(new DrawMesh('box', 'faded', Mat4::translation(-0.8, 0.0, -0.5)));
        $list->add(new DrawMesh('box', 'fading_in', Mat4::translation(0.8, 0.2, -0.5)));
        $list->add(new DrawMesh('box', 'base', Mat4::translation(0.0, -0.4, 1.0)));

        return $renderer->renderToImage($list, self::SIZE, self::SIZE);
    }

    /** @return list<string> */
    private static function programs(VioRenderer3D $renderer): array
    {
        return array_column($renderer->shaderCompileTimings(), 0);
    }

    public function testFadePrepassChangesNothingInTheImage(): void
    {
        $plain = $this->frame($this->renderer(true));
        $renderer = $this->renderer(true);
        $renderer->setFadePrepass(true);
        $faded = $this->frame($renderer);

        $max = 0;
        $differing = 0;
        for ($i = 0; $i < strlen($plain); $i++) {
            $d = abs(ord($plain[$i]) - ord($faded[$i]));
            $max = max($max, $d);
            $differing += $d > 2 ? 1 : 0;
        }
        self::assertSame(0, $differing, "the fade prepass image differs from the plain one (max {$max})");
        self::assertNotSame(str_repeat("\0", strlen($plain)), $plain);
        self::assertContains(self::frameProgram($renderer, 'default') . '#pzf', self::programs($renderer), 'the depth-only fade twin was used');
    }

    public function testFadePrepassOnTheMrtPathChangesNothingEither(): void
    {
        // PHPOLYGON_VIO_MRT=1 skips the php-vio version gate; the path is still taken only where the backend has MRT.
        $previous = getenv('PHPOLYGON_VIO_MRT');
        putenv('PHPOLYGON_VIO_MRT=1');
        try {
            $plain = $this->frame($this->renderer(true, gbuffer: true));
            $renderer = $this->renderer(true, gbuffer: true);
            $renderer->setFadePrepass(true);
            $faded = $this->frame($renderer);
        } finally {
            putenv($previous === false ? 'PHPOLYGON_VIO_MRT' : 'PHPOLYGON_VIO_MRT=' . $previous);
        }
        if (!$renderer->mrtActive()) {
            self::markTestSkipped('this backend does not take the MRT path for SSAO');
        }

        $differing = 0;
        for ($i = 0; $i < strlen($plain); $i++) {
            $differing += abs(ord($plain[$i]) - ord($faded[$i])) > 2 ? 1 : 0;
        }
        self::assertSame(0, $differing, 'the MRT fade prepass image differs from the plain one');
        self::assertContains(self::frameProgram($renderer, 'default_mrt') . '#pzf', self::programs($renderer));
    }

    /** @return iterable<string, array{ShaderQuality}> */
    public static function qualities(): iterable
    {
        yield 'full' => [ShaderQuality::Full];
        yield 'lite' => [ShaderQuality::Lite];
    }

    #[DataProvider('qualities')]
    public function testAWarmedPrepassCompilesNothingInTheFrame(ShaderQuality $quality): void
    {
        $renderer = $this->renderer(true, quality: $quality);
        $renderer->setFadePrepass(true);
        foreach ($renderer->warmMaterialPrograms() as $_) {
        }
        $warmed = self::programs($renderer);

        $this->frame($renderer);

        self::assertSame($warmed, self::programs($renderer));
        self::assertContains(self::frameProgram($renderer, 'default') . '#pz', $warmed);
        self::assertContains(self::frameProgram($renderer, 'default') . '#pzf', $warmed);
    }

    /** The id of $program as the last frame's base materials drew with it. */
    private static function frameProgram(VioRenderer3D $renderer, string $program): string
    {
        $variant = $renderer->frameBaseProgramVariant();

        return $variant === ProcModeShaderRegistry::BASE_VARIANT ? $program : $program . '@' . $variant;
    }

    public function testWithoutTheSettingNoFadeTwinIsBuilt(): void
    {
        $renderer = $this->renderer(true);
        $this->frame($renderer);

        self::assertSame([], preg_grep('/#pzf$/', self::programs($renderer)));
    }

    public function testFadePrepassWithoutThePrepassBuildsNothing(): void
    {
        $renderer = $this->renderer(false);
        $renderer->setFadePrepass(true);
        $this->frame($renderer);

        self::assertSame([], preg_grep('/#pzf$/', self::programs($renderer)));
    }

    public function testWarmCutoutTwinsBuildsTheCutoutProgramBeforeAnyMaterialNeedsIt(): void
    {
        MaterialRegistry::clear();
        MaterialRegistry::register('base', new Material(albedo: new Color(0.1, 0.6, 0.9), useEnvironmentMap: false));
        $off = $this->renderer(false);
        $off->warmShaders();
        foreach ($off->warmMaterialPrograms() as $_) {
        }
        self::assertNotContains('default@+cutout', self::programs($off));

        $on = $this->renderer(false);
        $on->setWarmCutoutTwins(true);
        $on->warmShaders();
        foreach ($on->warmMaterialPrograms() as $_) {
        }
        self::assertContains('default@+cutout', self::programs($on), 'derived from the plain material, none fades yet');

        // A faded material that arrives later draws with a program that is there already.
        MaterialRegistry::register('late_fade', (new Material(albedo: new Color(0.5, 0.5, 0.5), useEnvironmentMap: false))->withFadeDistance(3.0, 9.0));
        $compiled = count($on->shaderCompileTimings());
        $on->beginFrame();
        $on->endFrame();
        self::assertCount($compiled, $on->shaderCompileTimings(), 'the first frame with the faded material compiles nothing');
    }
}
