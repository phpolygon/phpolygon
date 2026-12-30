<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\Command\SetSky;
use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\Quality\AntiAliasing;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\VioRenderer3D;

/**
 * SetSky::$starSize, $starDensity and $starVariation: smaller, fewer and unequal stars. The stars are measured as
 * connected blobs of lit pixels in a black night sky.
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioStarShapeTest extends TestCase
{
    private const W = 1920;
    private const H = 1080;

    private ?\VioContext $ctx = null;

    protected function setUp(): void
    {
        $ctx = VioTestContext::create(self::W, self::H, ['shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache']);
        if ($ctx === null) {
            $this->markTestSkipped('vio_create(headless) unavailable');
        }
        if (!vio_supports_feature($ctx, VIO_FEATURE_3D_PIPELINE)) {
            vio_destroy($ctx);
            $this->markTestSkipped('backend has no 3D pipeline');
        }
        $this->ctx = $ctx;
    }

    protected function tearDown(): void
    {
        if ($this->ctx !== null) {
            vio_destroy($this->ctx);
            $this->ctx = null;
        }
    }

    public function testTheDefaultStarsNeverUseThePointProgram(): void
    {
        self::assertNotContains('sky_star_points', $this->programsAfter(new VioRenderer3D($this->context(), self::W, self::H)));
        self::assertContains('sky_star_points', $this->programsAfter(new VioRenderer3D($this->context(), self::W, self::H), 0.5));
    }

    public function testTheWarmBuildsThePointProgramsSoNoFrameDoes(): void
    {
        $renderer = new VioRenderer3D($this->context(), self::W, self::H);
        $renderer->setWarmPointStarPrograms(true);
        $steps = [];
        foreach ($renderer->warmMaterialPrograms() as $step) {
            $steps[] = $step->program;
        }
        self::assertContains('sky_star_points', $steps);

        $warmed = self::programs($renderer);
        self::assertContains('sky_star_points', $warmed);
        self::assertSame(\in_array('sky_stars_mrt', $warmed, true), \in_array('sky_star_points_mrt', $warmed, true));
        self::assertSame($warmed, $this->programsAfter($renderer, 0.5), 'the night frame compiles nothing');
    }

    public function testTheWarmLeavesThePointProgramsOutUnlessAsked(): void
    {
        $renderer = new VioRenderer3D($this->context(), self::W, self::H);
        foreach ($renderer->warmMaterialPrograms() as $_) {
        }

        self::assertNotContains('sky_star_points', self::programs($renderer));
    }

    public function testSmallerStarsCoverFewerPixelsAndStayAsMany(): void
    {
        $default = $this->stars();
        $small = $this->stars(size: 0.45);

        self::assertGreaterThan(100, count($default), 'there is a starfield to measure');
        self::assertLessThan(self::largeArea($default) * 0.6, self::largeArea($small), 'the large flakes shrink');
        self::assertGreaterThan(count($default) * 0.7, count($small), 'shrinking does not thin the sky out');
        self::assertLessThan(count($default) * 1.3, count($small));
    }

    public function testDensityThinsTheSky(): void
    {
        $default = count($this->stars());
        $half = count($this->stars(density: 0.5));

        self::assertGreaterThan($default * 0.35, $half);
        self::assertLessThan($default * 0.65, $half);
        self::assertCount(0, $this->stars(density: 0.0));
    }

    public function testVariationMakesTheStarsUnequal(): void
    {
        $even = self::faintToBright($this->stars(size: 0.8));
        $unequal = self::faintToBright($this->stars(size: 0.8, variation: 1.0));

        self::assertGreaterThan(0.75, $even, 'without variation most stars (the milky way\'s) are equally bright');
        self::assertLessThan(0.65, $unequal, "with it the faint ones are clearly fainter ({$even} -> {$unequal})");
    }

    public function testASmallStarDoesNotFlickerWhenTheCameraTurnsALittle(): void
    {
        // A third of a pixel of yaw: the light of the whole sky must stay the same.
        $still = array_sum(array_column($this->stars(size: 0.3, variation: 0.8), 'light'));
        $turned = array_sum(array_column($this->stars(size: 0.3, variation: 0.8, yaw: 0.0005), 'light'));

        self::assertEqualsWithDelta($still, $turned, $still * 0.1);
    }

    private function context(): \VioContext
    {
        self::assertNotNull($this->ctx);

        return $this->ctx;
    }

    /** @return list<string> ids of the programs the renderer holds after one night frame */
    private function programsAfter(VioRenderer3D $renderer, float $size = 1.0): array
    {
        $black = Color::black();
        $list = new RenderCommandList();
        $list->add(new SetCamera(Mat4::identity(), Mat4::perspective(deg2rad(60.0), self::W / self::H, 0.1, 100.0)));
        $list->add(new SetSky(new Vec3(0.0, -1.0, 0.0), $black, 0.0, $black, $black, $black, starBrightness: 1.0, starSize: $size));
        $renderer->renderToImage($list, 64, 36);

        return self::programs($renderer);
    }

    /** @return list<string> ids of the programs the renderer holds */
    private static function programs(VioRenderer3D $renderer): array
    {
        return array_keys((new \ReflectionProperty($renderer, 'shaderCache'))->getValue($renderer));
    }

    /**
     * @param list<array{area: int, peak: int, light: int}> $stars
     */
    private static function largeArea(array $stars): float
    {
        return self::quantile(array_column($stars, 'area'), 0.9);
    }

    /**
     * Peak of the 25th percentile star against the 90th.
     *
     * @param list<array{area: int, peak: int, light: int}> $stars
     */
    private static function faintToBright(array $stars): float
    {
        $peaks = array_column($stars, 'peak');

        return self::quantile($peaks, 0.25) / max(1.0, self::quantile($peaks, 0.9));
    }

    /** @param list<int> $values */
    private static function quantile(array $values, float $q): float
    {
        sort($values);

        return (float) ($values[(int) floor((count($values) - 1) * $q)] ?? 0);
    }

    /**
     * The stars of one frame: connected lit pixels (8 neighbours), with their area, brightest value and summed light.
     *
     * @return list<array{area: int, peak: int, light: int}>
     */
    private function stars(float $size = 1.0, float $density = 1.0, float $variation = 0.0, float $yaw = 0.0): array
    {
        self::assertNotNull($this->ctx);
        $renderer = new VioRenderer3D($this->ctx, self::W, self::H);
        $renderer->applySettings(new GraphicsSettings(antiAliasing: AntiAliasing::Off, bloom: false));
        $black = Color::black();
        $list = new RenderCommandList();
        $list->add(new SetCamera(
            Mat4::lookAt(new Vec3(0.0, 0.0, 0.0), new Vec3(sin($yaw), 0.7, -cos($yaw)), new Vec3(0.0, 1.0, 0.0)),
            Mat4::perspective(deg2rad(60.0), self::W / self::H, 0.1, 100.0),
        ));
        $list->add(new SetSky(
            new Vec3(0.0, -1.0, 0.0), $black, 0.0, $black, $black, $black,
            starBrightness: 1.0, starSize: $size, starDensity: $density, starVariation: $variation,
        ));
        $image = $renderer->renderToImage($list, self::W, self::H);

        // The milky way's glow is a dim wash; stars stand out above it.
        ini_set('memory_limit', '1G');
        $lit = [];
        for ($i = 0, $n = self::W * self::H; $i < $n; $i++) {
            $v = ord($image[$i * 4]);
            if ($v > 40) {
                $lit[$i] = $v;
            }
        }
        $stars = [];
        while ($lit !== []) {
            $stack = [array_key_first($lit)];
            $area = $peak = $light = 0;
            while ($stack !== []) {
                $i = array_pop($stack);
                if (!isset($lit[$i])) {
                    continue;
                }
                $area++;
                $peak = max($peak, $lit[$i]);
                $light += $lit[$i];
                unset($lit[$i]);
                foreach ([-self::W - 1, -self::W, -self::W + 1, -1, 1, self::W - 1, self::W, self::W + 1] as $step) {
                    if (isset($lit[$i + $step])) {
                        $stack[] = $i + $step;
                    }
                }
            }
            $stars[] = ['area' => $area, 'peak' => $peak, 'light' => $light];
        }

        return $stars;
    }
}
