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
use PHPolygon\Rendering\CubemapRegistry;
use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\PostProcess\FullscreenPass;
use PHPolygon\Rendering\PostProcess\FullscreenPassRegistry;
use PHPolygon\Rendering\PostProcess\PostStage;
use PHPolygon\Rendering\Quality\AntiAliasing;
use PHPolygon\Rendering\Quality\ShadowQuality;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\VioRenderer3D;

/**
 * A setting that is compiled into the programs drops every program at run time.
 * Everything that worked before must work afterwards: registered fullscreen
 * passes, the post-process programs the constructor built and the lazily built
 * storage-instance programs.
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioShaderRebuildTest extends TestCase
{
    private const SIZE = 48;

    private ?\VioContext $ctx = null;
    private ?VioRenderer3D $renderer = null;
    private string $pass = '';

    protected function setUp(): void
    {
        $ctx = VioTestContext::create(self::SIZE, self::SIZE, ['shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache']);
        if ($ctx === null) {
            $this->markTestSkipped('vio_create(headless) unavailable');
        }
        $this->ctx = $ctx;
        MeshRegistry::clear();
        MaterialRegistry::clear();
        CubemapRegistry::clear();
        FullscreenPassRegistry::clear();
        MeshRegistry::register('wall', BoxMesh::generate(40.0, 40.0, 0.1));
        MaterialRegistry::register('grey', new Material(albedo: new Color(0.3, 0.3, 0.3), roughness: 1.0));
        $this->pass = sys_get_temp_dir() . '/phpolygon-rebuild-' . getmypid() . '.frag.glsl';
        file_put_contents($this->pass, "#version 410 core\nin vec2 v_uv;\nuniform sampler2D u_source;\nout vec4 frag_color;\n"
            . "void main() {\n    frag_color = vec4(0.0, 0.0, texture(u_source, v_uv).r * 0.0 + 1.0, 1.0);\n}\n");
        $this->renderer = new VioRenderer3D($ctx, self::SIZE, self::SIZE);
    }

    protected function tearDown(): void
    {
        FullscreenPassRegistry::clear();
        MaterialRegistry::clear();
        MeshRegistry::clear();
        if ($this->pass !== '') {
            @unlink($this->pass);
        }
        $this->renderer = null;
        if ($this->ctx !== null) {
            vio_destroy($this->ctx);
            $this->ctx = null;
        }
    }

    private static function settings(AntiAliasing $aa, int $pointShadowLights, float $renderScale = 1.0, bool $gi = false): GraphicsSettings
    {
        return new GraphicsSettings(
            renderScale: $renderScale,
            shadowQuality: ShadowQuality::Off,
            antiAliasing: $aa,
            bloom: false,
            pointShadowLights: $pointShadowLights,
            screenSpaceGi: $gi,
        );
    }

    private function image(): string
    {
        self::assertNotNull($this->ctx);
        self::assertNotNull($this->renderer);
        $list = new RenderCommandList();
        $list->add(new SetCamera(Mat4::translation(0.0, 0.0, -3.0), Mat4::perspective(deg2rad(60.0), 1.0, 0.1, 100.0)));
        $list->add(new SetAmbientLight(new Color(1.0, 1.0, 1.0), 0.3));
        $list->add(new SetDirectionalLight(new Vec3(0.0, 0.0, -1.0), new Color(1.0, 1.0, 1.0), 0.5));
        $list->add(new DrawMesh('wall', 'grey', Mat4::identity()));
        for ($i = 0; $i < 3; $i++) {
            vio_begin($this->ctx);
            $this->renderer->beginFrame();
            $this->renderer->clear(new Color(0.0, 0.0, 0.0, 1.0));
            $this->renderer->render($list);
            $this->renderer->endFrame();
            vio_end($this->ctx);
        }
        $pixels = vio_read_pixels($this->ctx);
        self::assertIsString($pixels);
        return $pixels;
    }

    /** @return list<int> */
    private static function centre(string $rgba): array
    {
        return array_values((array) unpack('C4', substr($rgba, ((self::SIZE >> 1) * self::SIZE + (self::SIZE >> 1)) * 4, 4)));
    }

    /** @return list<string> */
    private function programs(): array
    {
        $cache = (new \ReflectionProperty(VioRenderer3D::class, 'shaderCache'))->getValue($this->renderer);
        self::assertIsArray($cache);
        return array_map(strval(...), array_keys($cache));
    }

    public function testAFullscreenPassStillRunsAfterARebuild(): void
    {
        self::assertNotNull($this->renderer);
        FullscreenPassRegistry::register(new FullscreenPass('blue', PostStage::Display, $this->pass));
        $this->renderer->applySettings(self::settings(AntiAliasing::Fxaa, 0));
        $before = self::centre($this->image());
        self::assertGreaterThan(200, $before[2], 'the pass runs');
        self::assertLessThan(40, $before[0]);

        $this->renderer->applySettings(self::settings(AntiAliasing::Fxaa, 2));
        $after = self::centre($this->image());

        self::assertContains('pass_blue', $this->programs(), 'the pass was compiled again');
        self::assertEqualsWithDelta($before[0], $after[0], 3);
        self::assertEqualsWithDelta($before[2], $after[2], 3);
    }

    public function testThePresentWithoutAntiAliasingStillWorksAfterARebuild(): void
    {
        self::assertNotNull($this->renderer);
        $this->renderer->applySettings(self::settings(AntiAliasing::Off, 0, 0.5));
        $before = self::centre($this->image());
        self::assertGreaterThan(20, $before[1], 'the wall is on screen');

        $this->renderer->applySettings(self::settings(AntiAliasing::Off, 2, 0.5));
        $after = self::centre($this->image());

        self::assertEqualsWithDelta($before[0], $after[0], 3);
        self::assertEqualsWithDelta($before[1], $after[1], 3);
        self::assertEqualsWithDelta($before[2], $after[2], 3);
    }

    public function testEveryProgramComesBackAfterARebuild(): void
    {
        self::assertNotNull($this->renderer);
        FullscreenPassRegistry::register(new FullscreenPass('blue', PostStage::Final, $this->pass));
        $this->renderer->applySettings(self::settings(AntiAliasing::Fxaa, 0, gi: true));
        $this->image();
        $storage = $this->renderer->warmStorageInstancing();
        $before = $this->programs();
        if ($this->renderer->mrtActive()) {
            self::assertContains('ssgi', $before, 'the denoised GI ran');
        }

        $this->renderer->applySettings(self::settings(AntiAliasing::Fxaa, 2, gi: true));
        $this->image();
        self::assertSame($storage, $this->renderer->warmStorageInstancing());

        self::assertSame([], array_values(array_diff($before, $this->programs())), 'programs lost by the rebuild');
    }
}
