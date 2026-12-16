<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Accessibility\AccessibilitySettings;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\SetAmbientLight;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\EmissionFlicker;
use PHPolygon\Rendering\FlickerWaveform;
use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\Quality\AntiAliasing;
use PHPolygon\Rendering\Quality\ScreenSpaceAO;
use PHPolygon\Rendering\Quality\ShadowQuality;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\VioRenderer3D;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/** An emissive box blinks with the animation clock, holds steady under reduced motion and is off with the effect. */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioEmissionFlickerTest extends TestCase
{
    private const SIZE = 64;

    public function testBlinkingFollowsTheClockAndTheComfortOptions(): void
    {
        $ctx = VioTestContext::create(self::SIZE, self::SIZE, ['shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache']);
        if ($ctx === null) {
            $this->markTestSkipped('vio_create(headless) unavailable');
        }
        MeshRegistry::clear();
        MaterialRegistry::clear();
        MeshRegistry::register('box', BoxMesh::generate(2.0, 2.0, 2.0));
        $base = new Material(albedo: new Color(0.0, 0.0, 0.0), emission: new Color(0.8, 0.8, 0.8), useEnvironmentMap: false);
        MaterialRegistry::register('steady', $base);
        // 1 Hz square wave, full depth: dark half a second, lit half a second.
        MaterialRegistry::register('blink', $base->withEmissionFlicker(new EmissionFlicker(1.0, 1.0, FlickerWaveform::Square)));
        try {
            $renderer = new VioRenderer3D($ctx, self::SIZE, self::SIZE);
            $settings = new GraphicsSettings(shadowQuality: ShadowQuality::Off, antiAliasing: AntiAliasing::Off, ambientOcclusion: ScreenSpaceAO::Off, bloom: false);
            $renderer->applySettings($settings);
            $shot = function (string $material, float $time) use ($renderer): int {
                $renderer->setAnimationTime($time);
                $l = new RenderCommandList();
                $l->add(new SetCamera(Mat4::lookAt(new Vec3(0.0, 0.0, 4.0), new Vec3(0.0, 0.0, 0.0), new Vec3(0.0, 1.0, 0.0)), Mat4::perspective(deg2rad(40.0), 1.0, 0.1, 60.0)));
                $l->add(new SetAmbientLight(new Color(1.0, 1.0, 1.0), 0.0));
                $l->add(new DrawMesh('box', $material, Mat4::identity()));
                $img = $renderer->renderToImage($l, self::SIZE, self::SIZE, new Color(0.0, 0.0, 0.0));

                return ord($img[(32 * self::SIZE + 32) * 4]);
            };

            $steady = $shot('steady', 0.0);
            self::assertGreaterThan(80, $steady);
            // square of a sine: lit around t = 0.25, dark around t = 0.75
            $lit = $shot('blink', 0.25);
            $dark = $shot('blink', 0.75);
            fprintf(STDERR, "[flicker] steady %d, lit %d, dark %d\n", $steady, $lit, $dark);
            self::assertEqualsWithDelta($steady, $lit, 2);
            self::assertLessThan(12, $dark);

            $renderer->applySettings($settings->with(effects: [EmissionFlicker::EFFECT => false]));
            self::assertEqualsWithDelta($steady, $shot('blink', 0.75), 2, 'the effect switched off: steady');
            $renderer->applySettings($settings->with(accessibility: new AccessibilitySettings(reducedMotion: true)));
            self::assertEqualsWithDelta($steady, $shot('blink', 0.75), 2, 'reduced motion: steady and full');
            $renderer->applySettings($settings->with(accessibility: new AccessibilitySettings(flashLimit: true)));
            self::assertGreaterThan($steady / 3, $shot('blink', 0.75), 'flash limit: half depth, never dark');
            $renderer->applySettings($settings);
            self::assertLessThan(12, $shot('blink', 0.75), 'and back');
            self::assertEqualsWithDelta($steady, $shot('steady', 0.75), 2, 'a material without a flicker never changes');
        } finally {
            vio_destroy($ctx);
        }
    }
}
