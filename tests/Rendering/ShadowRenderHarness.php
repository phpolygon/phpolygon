<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\SkippedWithMessageException;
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
use PHPolygon\Rendering\Quality\AntiAliasing;
use PHPolygon\Rendering\Quality\ScreenSpaceAO;
use PHPolygon\Rendering\Quality\ShadowCascades;
use PHPolygon\Rendering\Quality\ShadowQuality;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\VioRenderer3D;

/**
 * Shared scaffolding of the sun-shadow render tests: one headless vio context
 * and one renderer per test class (compiling the scene programs is the slow
 * part on a software adapter, so the renderer is kept and gets its settings
 * swapped with applySettings(), which also exercises the deferred rebuild),
 * a ground plane lit by one directional light, small images. Software adapters
 * (WARP) are enough to compare what two settings draw; they say nothing about
 * GPU timing.
 *
 * A test class calls gpuBoot() from setUpBeforeClass() and gpuShutdown() from
 * tearDownAfterClass().
 */
trait ShadowRenderHarness
{
    private const int SW = 96;
    private const int SH = 64;

    private static ?\VioContext $gpuCtx = null;
    private static ?VioRenderer3D $gpuRenderer = null;

    /** @param array<string, mixed> $options extra vio_create options (VioTestContext picks backend and adapter) */
    private static function gpuBoot(array $options = []): void
    {
        // A shader cache on disk: the scene programs compile once per machine, not once per test run.
        $ctx = VioTestContext::create(self::SW, self::SH, $options + ['shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache']);
        if ($ctx === null) {
            throw new SkippedWithMessageException('vio_create(headless) unavailable');
        }
        if (!vio_supports_feature($ctx, VIO_FEATURE_3D_PIPELINE)) {
            vio_destroy($ctx);
            throw new SkippedWithMessageException('backend has no 3D pipeline');
        }
        self::$gpuCtx = $ctx;
        MeshRegistry::clear();
        MaterialRegistry::clear();
        CubemapRegistry::clear();
        MeshRegistry::register('box', BoxMesh::generate(1.0, 1.0, 1.0));
        MaterialRegistry::register('orange', new Material(albedo: new Color(0.9, 0.4, 0.15), useEnvironmentMap: false));
        MaterialRegistry::register('ground', new Material(albedo: new Color(0.7, 0.7, 0.7), useEnvironmentMap: false));
    }

    private static function gpuShutdown(): void
    {
        self::$gpuRenderer = null;
        if (self::$gpuCtx !== null) {
            vio_destroy(self::$gpuCtx);
            self::$gpuCtx = null;
        }
    }

    private static function shadowSettings(ShadowCascades $cascades, ShadowQuality $quality, float $shadowDistance): GraphicsSettings
    {
        return new GraphicsSettings(
            shadowQuality: $quality,
            shadowDistance: $shadowDistance,
            antiAliasing: AntiAliasing::Off,
            ambientOcclusion: ScreenSpaceAO::Off,
            bloom: false,
            shadowCascades: $cascades,
        );
    }

    /**
     * The class's shared renderer, switched to these shadow settings (the
     * rebuild of the shadow targets happens at its next frame). The renderer's
     * own caches survive: use freshRenderer() where a test needs none.
     */
    private function shadowRenderer(ShadowCascades $cascades = new ShadowCascades(), ShadowQuality $quality = ShadowQuality::Low, float $shadowDistance = 50.0): VioRenderer3D
    {
        $settings = self::shadowSettings($cascades, $quality, $shadowDistance);
        if (self::$gpuRenderer === null) {
            self::assertNotNull(self::$gpuCtx);
            self::$gpuRenderer = new VioRenderer3D(self::$gpuCtx, self::SW, self::SH, $settings);
        }
        self::$gpuRenderer->applySettings($settings);

        return self::$gpuRenderer;
    }

    /** A renderer of its own (compiles its programs again: slow on a software adapter). */
    private function freshRenderer(ShadowCascades $cascades = new ShadowCascades(), ShadowQuality $quality = ShadowQuality::Low, float $shadowDistance = 50.0): VioRenderer3D
    {
        self::assertNotNull(self::$gpuCtx);

        return new VioRenderer3D(self::$gpuCtx, self::SW, self::SH, self::shadowSettings($cascades, $quality, $shadowDistance));
    }

    /** The big ground plane every test scene starts from. */
    private function groundDraw(float $size = 400.0): DrawMesh
    {
        return new DrawMesh('box', 'ground', Mat4::translation(0.0, -1.0, 0.0)->multiply(Mat4::scaling($size, 0.2, $size)));
    }

    /** @param list<object> $draws @return string RGBA8 */
    private function renderShadowScene(VioRenderer3D $renderer, array $draws, ?Vec3 $eye = null, ?Vec3 $sun = null, ?Vec3 $lookAt = null): string
    {
        $list = new RenderCommandList();
        $list->add(new SetCamera(
            Mat4::lookAt($eye ?? new Vec3(0.0, 6.0, 10.0), $lookAt ?? new Vec3(0.0, 0.0, 0.0), new Vec3(0.0, 1.0, 0.0)),
            Mat4::perspective(deg2rad(60.0), self::SW / self::SH, 0.1, 400.0),
        ));
        $list->add(new SetAmbientLight(new Color(1.0, 1.0, 1.0), 0.25));
        $list->add(new SetDirectionalLight($sun ?? new Vec3(0.4, -1.0, 0.3), new Color(1.0, 1.0, 1.0), 2.0));
        foreach ($draws as $draw) {
            $list->add($draw);
        }
        $image = $renderer->renderToImage($list, self::SW, self::SH, new Color(0.05, 0.05, 0.08));
        self::assertSame(self::SW * self::SH * 4, strlen($image));

        return $image;
    }

    /** Value of a private renderer property. */
    private static function rendererProperty(VioRenderer3D $renderer, string $name): mixed
    {
        return (new \ReflectionProperty(VioRenderer3D::class, $name))->getValue($renderer);
    }

    /**
     * The renderer's sun-cascade depth targets, in cascade order.
     *
     * @return list<\VioRenderTarget>
     */
    private static function cascadeTargets(VioRenderer3D $renderer): array
    {
        $targets = self::rendererProperty($renderer, 'cascadeShadowTargets');
        self::assertIsArray($targets);
        $out = [];
        foreach ($targets as $t) {
            self::assertInstanceOf(\VioRenderTarget::class, $t);
            $out[] = $t;
        }

        return $out;
    }

    /** Width in texels of a render target. */
    private static function targetWidth(\VioRenderTarget $target): int
    {
        $size = vio_texture_size(vio_render_target_texture($target));
        return $size[0];
    }

    /** Pixels whose colour differs by more than $threshold in some channel (alpha ignored). */
    private static function differingPixels(string $a, string $b, int $threshold = 40): int
    {
        $n = 0;
        for ($i = 0; $i < strlen($a); $i += 4) {
            $d = max(abs(ord($a[$i]) - ord($b[$i])), abs(ord($a[$i + 1]) - ord($b[$i + 1])), abs(ord($a[$i + 2]) - ord($b[$i + 2])));
            if ($d > $threshold) {
                $n++;
            }
        }

        return $n;
    }

    /**
     * $candidate draws the shadows of $reference: the shadows are a real part of the
     * picture (more than 300 pixels differ between $bare, the scene without casters, and
     * $reference) and $candidate differs from $reference by at most 5 % of that area.
     * Measured on WARP (2026-11-14) the difference between the two settings compared in
     * these tests is 0 pixels against shadow areas of 487 to 621.
     */
    private static function assertSameShadows(string $bare, string $reference, string $candidate, string $message): void
    {
        $area = self::differingPixels($bare, $reference);
        self::assertGreaterThan(300, $area, $message . ': the scene has shadows to compare');
        $diff = self::differingPixels($reference, $candidate);
        self::assertLessThanOrEqual(0.05 * $area, $diff, sprintf('%s: %d pixels differ, the shadows cover %d', $message, $diff, $area));
    }

    /** Sum of the absolute RGB channel differences of two RGBA images (alpha ignored). */
    private static function imageDiff(string $a, string $b): int
    {
        $sum = 0;
        $n = strlen($a);
        for ($i = 0; $i < $n; $i += 4) {
            $sum += abs(ord($a[$i]) - ord($b[$i])) + abs(ord($a[$i + 1]) - ord($b[$i + 1])) + abs(ord($a[$i + 2]) - ord($b[$i + 2]));
        }

        return $sum;
    }
}
