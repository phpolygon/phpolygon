<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\SetAmbientLight;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\VioRenderer3D;

/**
 * The depth-only twins of the mesh programs (depth prepass, fade prepass, meshlet prepass) with ray
 * queries compiled in. The twin returns at once, so DXC drops the dead ray query but kept a ray
 * tracing module flag, and the DXIL validator refused every twin on D3D12 Shader Model 6
 * ("Flags must match usage"). The image did not show it: the prepass fell back to the full program.
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
#[RunTestsInSeparateProcesses]
final class VioDepthTwinRayQueryTest extends TestCase
{
    private const int W = 64;
    private const int H = 48;

    private ?\VioContext $ctx = null;
    /** @var list<string> */
    private array $warnings = [];

    protected function setUp(): void
    {
        $ctx = VioTestContext::create(self::W, self::H, ['shader_model' => 6, 'headless_hardware' => true, 'shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache']);
        if ($ctx === null) {
            $this->markTestSkipped('vio_create(headless) unavailable');
        }
        $this->ctx = $ctx;
        MeshRegistry::clear();
        MaterialRegistry::clear();
        MeshRegistry::register('box', BoxMesh::generate(2.0, 2.0, 2.0));
        MaterialRegistry::register('stone', new Material(albedo: new Color(0.7, 0.7, 0.7)));
        // A distance fade, so the fade twin is wanted as well.
        MaterialRegistry::register('fading', new Material(albedo: new Color(0.7, 0.3, 0.3), fadeDistance: [20.0, 30.0]));
        set_error_handler(function (int $level, string $message): bool {
            $this->warnings[] = $message;
            return true;
        });
    }

    protected function tearDown(): void
    {
        restore_error_handler();
        MaterialRegistry::clear();
        MeshRegistry::clear();
        if ($this->ctx !== null) {
            vio_destroy($this->ctx);
            $this->ctx = null;
        }
    }

    public function testEveryDepthTwinCompilesWithRayTracing(): void
    {
        $renderer = $this->renderer();
        iterator_count($renderer->warmMaterialPrograms());

        $programs = array_keys($this->property($renderer, 'shaderCache'));
        $bases = array_values(array_filter(
            $programs,
            // The cut-out programs draw materials that may discard: those stay out of the prepass.
            static fn (string $id): bool => str_starts_with($id, 'default') && !str_contains($id, '#') && !str_contains($id, '+cutout'),
        ));
        self::assertContains('default', $bases);
        foreach ($bases as $base) {
            self::assertContains($base . '#pz', $programs, "depth prepass twin of {$base}");
            self::assertContains($base . '#pzf', $programs, "fade prepass twin of {$base}");
        }

        if ($renderer->meshShadersAvailable()) {
            $meshlet = new \ReflectionMethod($renderer, 'meshletShader');
            self::assertNotNull($meshlet->invoke($renderer, 'default', true), 'meshlet prepass twin');
        }

        $list = new RenderCommandList();
        $list->add(new SetCamera(
            Mat4::lookAt(new Vec3(0.0, 2.0, 6.0), new Vec3(0, 0, 0), new Vec3(0, 1, 0)),
            Mat4::perspective(deg2rad(50.0), self::W / self::H, 0.1, 100.0),
        ));
        $list->add(new SetAmbientLight(new Color(0.5, 0.5, 0.5), 1.0));
        $list->add(new DrawMesh('box', 'stone', Mat4::identity()));
        $renderer->renderToImage($list, self::W, self::H, new Color(0.1, 0.2, 0.4, 1.0));

        self::assertSame([], $this->warnings, 'no shader failed to compile');
    }

    public function testATwinThatDoesNotCompileIsNotCompiledAgain(): void
    {
        $renderer = $this->renderer();
        iterator_count($renderer->warmMaterialPrograms());

        // A program whose twin cannot compile: every prepass bind asks for it again.
        $sources = new \ReflectionProperty($renderer, 'programSources');
        $all = $sources->getValue($renderer);
        $all['broken'] = [$all['default'][0], "#version 410 core\nvoid main() { this does not compile }\n"];
        $sources->setValue($renderer, $all);
        $twin = new \ReflectionMethod($renderer, 'depthOnlyShader');

        self::assertNull($twin->invoke($renderer, 'broken'));
        $compiles = count($renderer->shaderCompileTimings());
        self::assertNull($twin->invoke($renderer, 'broken'));
        self::assertNull($twin->invoke($renderer, 'broken'));
        self::assertCount($compiles, $renderer->shaderCompileTimings(), 'the failure is remembered');
    }

    /**
     * The full program is no stand-in for a missing fade twin: it discards nothing, so it wrote depth for faded
     * pixels and left holes through to the clear colour.
     */
    public function testWithoutItsFadeTwinAFadedDrawLeavesTheImageAsWithoutTheFadePrepass(): void
    {
        MaterialRegistry::register('gone', new Material(albedo: new Color(0.7, 0.3, 0.3), fadeDistance: [1.0, 2.0]));
        $list = static function (): RenderCommandList {
            $list = new RenderCommandList();
            $list->add(new SetCamera(
                Mat4::lookAt(new Vec3(0.0, 4.0, 6.0), new Vec3(0, 0, 0), new Vec3(0, 1, 0)),
                Mat4::perspective(deg2rad(50.0), self::W / self::H, 0.1, 100.0),
            ));
            $list->add(new SetAmbientLight(new Color(0.5, 0.5, 0.5), 1.0));
            $list->add(new DrawMesh('box', 'stone', Mat4::translation(0.0, -2.0, -1.0)));
            $list->add(new DrawMesh('box', 'gone', Mat4::translation(0.0, 0.0, 1.0)));

            return $list;
        };
        $clear = new Color(0.1, 0.2, 0.4, 1.0);

        $plain = $this->renderer(rayTracing: false);
        $plain->setFadePrepass(false);
        iterator_count($plain->warmMaterialPrograms());
        $expected = $plain->renderToImage($list(), self::W, self::H, $clear);

        $renderer = $this->renderer(rayTracing: false);
        iterator_count($renderer->warmMaterialPrograms());
        // As after a compile failure of every fade twin.
        $cache = new \ReflectionProperty($renderer, 'shaderCache');
        $programs = $cache->getValue($renderer);
        $failed = [];
        foreach (array_keys($programs) as $id) {
            if (str_ends_with($id, '#pzf')) {
                unset($programs[$id]);
                $failed[$id] = true;
            }
        }
        self::assertNotSame([], $failed);
        $cache->setValue($renderer, $programs);
        (new \ReflectionProperty($renderer, 'depthTwinFailed'))->setValue($renderer, $failed);

        self::assertSame($expected, $renderer->renderToImage($list(), self::W, self::H, $clear));
    }

    private function renderer(bool $rayTracing = true): VioRenderer3D
    {
        self::assertNotNull($this->ctx);
        $renderer = new VioRenderer3D($this->ctx, self::W, self::H);
        $renderer->applySettings(new GraphicsSettings(
            depthPrepass: true,
            meshShaders: true,
            bindlessMaterials: true,
            rayTracedShadows: $rayTracing,
            rayTracedReflections: $rayTracing,
            rayTracedGi: $rayTracing,
        ));
        $renderer->setFadePrepass(true);
        if ($rayTracing && !$renderer->graphicsCapabilities()->rayTracing) {
            $this->markTestSkipped('this device or backend has no ray queries (D3D12 needs Shader Model 6.5)');
        }

        return $renderer;
    }

    /** @return array<string, mixed> */
    private function property(VioRenderer3D $renderer, string $name): array
    {
        return (new \ReflectionProperty($renderer, $name))->getValue($renderer);
    }
}
