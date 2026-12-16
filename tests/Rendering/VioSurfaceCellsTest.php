<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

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
use PHPolygon\Rendering\Quality\AntiAliasing;
use PHPolygon\Rendering\Quality\ScreenSpaceAO;
use PHPolygon\Rendering\Quality\ShadowQuality;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\SurfaceVariation;
use PHPolygon\Rendering\VioRenderer3D;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * The per-cell tint of the pattern cell modes follows the joints of the pattern: inside one cell of the pattern the brightness
 * change is one value, different cells differ. Cells of bricks and hexagons are computed here from the pattern's own maths.
 */
#[RequiresPhpExtension('vio')]
#[Group('native-gpu')]
#[Group('gpu')]
final class VioSurfaceCellsTest extends TestCase
{
    private const SIZE = 256;

    public function testTheTintIsOneValuePerCellOfThePattern(): void
    {
        $ctx = VioTestContext::create(self::SIZE, self::SIZE, ['shader_cache' => sys_get_temp_dir() . '/phpolygon-test-shader-cache']);
        if ($ctx === null) {
            $this->markTestSkipped('vio_create(headless) unavailable');
        }
        MeshRegistry::clear();
        MaterialRegistry::clear();
        MeshRegistry::register('floor', BoxMesh::generate(8.0, 0.2, 8.0));
        $normalScale = 1.0;
        foreach (['bricks', 'hexagons', 'cracked'] as $pattern) {
            $base = (new Material(albedo: new Color(0.5, 0.5, 0.5), roughness: 0.9, normalPattern: $pattern, normalScale: $normalScale, normalIntensity: 0.0, useEnvironmentMap: false))
                ->withPatternWorldScale(1.0);
            MaterialRegistry::register("plain_{$pattern}", $base);
            MaterialRegistry::register("varied_{$pattern}", $base->withSurfaceVariation(match ($pattern) {
                'bricks' => SurfaceVariation::forBricks($normalScale, 1.0, originX: 1200.0, tint: 0.3, roughness: 0.0, tilt: 0.0, seed: 5.0),
                'hexagons' => SurfaceVariation::forHexagons(originX: 1200.0, tint: 0.3, roughness: 0.0, tilt: 0.0, seed: 5.0),
                'cracked' => SurfaceVariation::forCracked(originX: 1200.0, tint: 0.3, roughness: 0.0, tilt: 0.0, seed: 5.0),
            }));
        }
        try {
            $renderer = new VioRenderer3D($ctx, self::SIZE, self::SIZE);
            $renderer->applySettings(new GraphicsSettings(shadowQuality: ShadowQuality::Off, antiAliasing: AntiAliasing::Off, ambientOcclusion: ScreenSpaceAO::Off, bloom: false));
            $shot = function (string $material) use ($renderer): array {
                $l = new RenderCommandList();
                $l->add(new SetCamera(Mat4::lookAt(new Vec3(0.0, 5.0, 0.0), new Vec3(0.0, 0.0, 0.0), new Vec3(0.0, 0.0, -1.0)), Mat4::orthographic(-2.0, 2.0, -2.0, 2.0, 0.1, 20.0)));
                $l->add(new SetAmbientLight(new Color(1.0, 1.0, 1.0), 0.25));
                $l->add(new SetDirectionalLight((new Vec3(-0.2, -1.0, -0.1))->normalize(), new Color(1.0, 1.0, 1.0), 0.4));
                $l->add(new DrawMesh('floor', $material, Mat4::translation(0.0, -0.1, 0.0)));
                $img = $renderer->renderToImage($l, self::SIZE, self::SIZE, new Color(0.0, 0.0, 0.0));
                $out = [];
                for ($i = 0, $n = self::SIZE * self::SIZE; $i < $n; $i++) {
                    $out[$i] = ord($img[$i * 4]);
                }

                return $out;
            };

            foreach (['bricks', 'hexagons', 'cracked'] as $pattern) {
                $plain = $shot("plain_{$pattern}");
                $varied = $shot("varied_{$pattern}");
                $ratio = [];
                foreach ($plain as $i => $v) {
                    $ratio[$i] = $v > 20 ? $varied[$i] / $v : 1.0;
                }
                // Neighbouring pixels (away from joints) share one tint; many different tints over the floor.
                $same = 0;
                $pairs = 0;
                $levels = [];
                for ($y = 8; $y < self::SIZE - 8; $y++) {
                    for ($x = 8; $x < self::SIZE - 9; $x++) {
                        $i = $y * self::SIZE + $x;
                        $pairs++;
                        $same += abs($ratio[$i] - $ratio[$i + 1]) < 0.025 ? 1 : 0;
                        $levels[(string) round($ratio[$i], 2)] = true;
                    }
                }
                fprintf(STDERR, "[surface-cells] %s: %.1f%% equal neighbours, %d tint levels\n", $pattern, 100.0 * $same / $pairs, count($levels));
                self::assertGreaterThan(0.9, $same / $pairs, "$pattern: the tint is flat inside a cell");
                self::assertGreaterThanOrEqual(6, count($levels), "$pattern: cells differ");

                if ($pattern === 'cracked') {
                    continue;
                }
                // The same cells as the pattern: group pixels by the pattern's own cell and look at the spread inside each.
                $cell = static function (float $x, float $z) use ($pattern, $normalScale): string {
                    $u = $x * $normalScale;
                    $v = $z * $normalScale;
                    if ($pattern === 'bricks') {
                        $row = floor($v);

                        return floor(($u + fmod(fmod($row, 2.0) + 2.0, 2.0) * 0.25) / 0.5) . ':' . $row;
                    }
                    $hx = $u * 5.0;
                    $hz = $v * 5.0;

                    return floor($hx + $hz * 0.5) . ':' . floor($hz * 0.866);
                };
                $groups = [];
                for ($y = 8; $y < self::SIZE - 8; $y++) {
                    for ($x = 8; $x < self::SIZE - 8; $x++) {
                        $wx = ($x + 0.5) / self::SIZE * 4.0 - 2.0;
                        $wz = ($y + 0.5) / self::SIZE * 4.0 - 2.0;
                        $id = $cell($wx, $wz);
                        // Interior pixels only: the neighbourhood belongs to the same cell.
                        $inside = true;
                        foreach ([[-0.03, 0.0], [0.03, 0.0], [0.0, -0.03], [0.0, 0.03]] as [$dx, $dz]) {
                            $inside = $inside && $cell($wx + $dx, $wz + $dz) === $id;
                        }
                        if ($inside) {
                            $groups[$id][] = $ratio[$y * self::SIZE + $x];
                        }
                    }
                }
                $means = [];
                $worst = 0.0;
                foreach ($groups as $values) {
                    if (count($values) < 40) {
                        continue;
                    }
                    $mean = array_sum($values) / count($values);
                    $var = array_sum(array_map(static fn (float $v): float => ($v - $mean) ** 2, $values)) / count($values);
                    $means[] = $mean;
                    $worst = max($worst, sqrt($var));
                }
                $meanOfMeans = array_sum($means) / count($means);
                $spreadOfMeans = sqrt(array_sum(array_map(static fn (float $v): float => ($v - $meanOfMeans) ** 2, $means)) / count($means));
                fprintf(STDERR, "[surface-cells] %s: %d cells, worst spread inside %.3f, spread between %.3f\n", $pattern, count($means), $worst, $spreadOfMeans);
                self::assertLessThan(0.03, $worst, "$pattern: one tint per cell of the pattern");
                self::assertGreaterThan(0.025, $spreadOfMeans, "$pattern: the cells differ from one another");
            }
        } finally {
            vio_destroy($ctx);
        }
    }
}
