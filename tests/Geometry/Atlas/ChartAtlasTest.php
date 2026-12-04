<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Geometry\Atlas;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PHPolygon\Geometry\Atlas\AtlasPageShape;
use PHPolygon\Geometry\Atlas\ChartAtlas;
use PHPolygon\Geometry\Atlas\ChartAtlasOptions;
use PHPolygon\Geometry\Atlas\ChartAtlasResult;
use PHPolygon\Geometry\Atlas\ChartRotation;

require_once __DIR__ . '/AtlasTestMeshes.php';

/**
 * @phpstan-import-type Mesh from AtlasTestMeshes
 */
final class ChartAtlasTest extends TestCase
{
    /** @return iterable<string, array{0: string, 1: float, 2: ChartAtlasOptions}> */
    public static function layouts(): iterable
    {
        foreach (['torus', 'capsule', 'cluster', 'ring'] as $mesh) {
            yield "$mesh, aligned" => [$mesh, 300.0, new ChartAtlasOptions()];
            yield "$mesh, square power of two" => [$mesh, 300.0, new ChartAtlasOptions(shape: AtlasPageShape::SquarePowerOfTwo)];
            yield "$mesh, power of two, quarter turns, padding 2" => [$mesh, 220.0, new ChartAtlasOptions(padding: 2, shape: AtlasPageShape::PowerOfTwo, rotation: ChartRotation::QuarterTurns)];
        }
        yield 'cluster, no rotation, padding 5' => ['cluster', 300.0, new ChartAtlasOptions(padding: 5, rotation: ChartRotation::None)];
        yield 'cluster, no splitting' => ['cluster', 300.0, new ChartAtlasOptions(minFill: 0.0)];
        yield 'cluster, density forced down' => ['cluster', 900.0, new ChartAtlasOptions(maxSize: 256)];
        yield 'cluster, coarse, many small charts' => ['cluster', 40.0, new ChartAtlasOptions()];
        yield 'spiky, aligned' => ['spiky', 300.0, new ChartAtlasOptions()];
        yield 'spiky, every crumb a chart' => ['spiky', 300.0, new ChartAtlasOptions(crumbSize: 0.0)];
    }

    public function testCrumbsJoinANeighbourInsteadOfPayingForTheirOwnPadding(): void
    {
        // At this density the spikes' flanks are under four texels both ways.
        $mesh = self::mesh('spiky');
        $apart = ChartAtlas::build($mesh['positions'], $mesh['indices'], 300.0, new ChartAtlasOptions(crumbSize: 0.0));
        $merged = ChartAtlas::build($mesh['positions'], $mesh['indices'], 300.0);

        self::assertGreaterThan(100, $apart->chartCount, 'the mesh has no crumbs to merge');
        self::assertLessThan($apart->chartCount / 3, $merged->chartCount);
        self::assertLessThan($apart->width * $apart->height * 0.8, $merged->width * $merged->height);
        self::assertLessThan(count($apart->remap), count($merged->remap));
    }

    #[DataProvider('layouts')]
    public function testChartsNeverShareATexelWithinTheirPadding(string $name, float $density, ChartAtlasOptions $options): void
    {
        $mesh = self::mesh($name);
        $atlas = ChartAtlas::build($mesh['positions'], $mesh['indices'], $density, $options);

        $owner = [];
        $clashes = $outside = 0;
        $pad = $options->padding - 1e-4;
        foreach ($atlas->faceChart as $face => $chart) {
            $t = self::triangle($atlas, $face);
            $x0 = (int) floor(min($t[0], $t[2], $t[4]) - $pad - 0.5);
            $x1 = (int) ceil(max($t[0], $t[2], $t[4]) + $pad);
            $y0 = (int) floor(min($t[1], $t[3], $t[5]) - $pad - 0.5);
            $y1 = (int) ceil(max($t[1], $t[3], $t[5]) + $pad);
            for ($y = $y0; $y <= $y1; $y++) {
                for ($x = $x0; $x <= $x1; $x++) {
                    if (self::distance($t, $x + 0.5, $y + 0.5) >= $pad) {
                        continue;
                    }
                    if ($x < 0 || $y < 0 || $x >= $atlas->width || $y >= $atlas->height) {
                        $outside++;
                        continue;
                    }
                    $at = $y * $atlas->width + $x;
                    $owner[$at] ??= $chart;
                    if ($owner[$at] !== $chart) {
                        $clashes++;
                    }
                }
            }
        }

        self::assertSame(0, $clashes, 'texels claimed by two charts');
        self::assertSame(0, $outside, 'padding reaches past the page');
    }

    #[DataProvider('layouts')]
    public function testResultIsAConsistentRemeshInsideThePage(string $name, float $density, ChartAtlasOptions $options): void
    {
        $mesh = self::mesh($name);
        $atlas = ChartAtlas::build($mesh['positions'], $mesh['indices'], $density, $options);

        $count = count($atlas->remap);
        self::assertCount($count * 2, $atlas->uvs);
        self::assertCount($count, $atlas->axes);
        self::assertCount(count($mesh['indices']), $atlas->indices);
        self::assertCount(intdiv(count($mesh['indices']), 3), $atlas->faceAxis);
        self::assertCount(intdiv(count($mesh['indices']), 3), $atlas->faceChart);
        foreach ($atlas->uvs as $value) {
            self::assertTrue($value >= 0.0 && $value <= 1.0, "uv $value");
        }
        $chartOfVertex = [];
        $wrong = 0;
        foreach ($atlas->indices as $corner => $vertex) {
            $face = intdiv($corner, 3);
            $wrong += $atlas->remap[$vertex] === $mesh['indices'][$corner] ? 0 : 1;
            $wrong += $atlas->axes[$vertex] === $atlas->faceAxis[$face] ? 0 : 1;
            $chartOfVertex[$vertex] ??= $atlas->faceChart[$face];
            $wrong += $chartOfVertex[$vertex] === $atlas->faceChart[$face] ? 0 : 1;
        }
        self::assertSame(0, $wrong);
        self::assertSame($count, count($chartOfVertex), 'unused atlas vertices');
        self::assertSame($atlas->chartCount, count(array_unique($atlas->faceChart)));
        self::assertLessThanOrEqual($options->maxSize, max($atlas->width, $atlas->height));
        switch ($options->shape) {
            case AtlasPageShape::SquarePowerOfTwo:
                self::assertSame($atlas->width, $atlas->height);
                // no break
            case AtlasPageShape::PowerOfTwo:
                self::assertSame(0, $atlas->width & ($atlas->width - 1));
                self::assertSame(0, $atlas->height & ($atlas->height - 1));
                break;
            case AtlasPageShape::Aligned:
                self::assertSame(0, $atlas->width % $options->alignment);
                self::assertSame(0, $atlas->height % $options->alignment);
                break;
        }
    }

    /**
     * Every edge is as long in texels as it is in the chart's projection plane, times the density:
     * holds for any turn of a chart, and the sign of the area shows it was not mirrored.
     */
    #[DataProvider('layouts')]
    public function testEveryTriangleHasTheDensityTheAtlasReports(string $name, float $density, ChartAtlasOptions $options): void
    {
        $mesh = self::mesh($name);
        $atlas = ChartAtlas::build($mesh['positions'], $mesh['indices'], $density, $options);

        self::assertSame($density, $atlas->requestedDensity);
        if ($options->maxSize >= 2048) {
            self::assertSame($density, $atlas->density);
        }
        $worst = 0.0;
        $mirrored = 0;
        foreach ($atlas->faceAxis as $face => $facing) {
            [$iu, $iv] = ChartAtlas::plane(intdiv($facing, 2));
            $t = self::triangle($atlas, $face);
            $p = [];
            for ($k = 0; $k < 3; $k++) {
                $v = $mesh['indices'][$face * 3 + $k];
                $p[] = $mesh['positions'][$v * 3 + $iu] * $atlas->density;
                $p[] = $mesh['positions'][$v * 3 + $iv] * $atlas->density;
            }
            foreach ([[0, 2], [2, 4], [4, 0]] as [$a, $b]) {
                $uv = hypot($t[$b] - $t[$a], $t[$b + 1] - $t[$a + 1]);
                $flat = hypot($p[$b] - $p[$a], $p[$b + 1] - $p[$a + 1]);
                $worst = max($worst, abs($uv - $flat));
            }
            $uvArea = ($t[2] - $t[0]) * ($t[5] - $t[1]) - ($t[4] - $t[0]) * ($t[3] - $t[1]);
            $flatArea = ($p[2] - $p[0]) * ($p[5] - $p[1]) - ($p[4] - $p[0]) * ($p[3] - $p[1]);
            if (abs($flatArea) > 1e-3 && $uvArea * $flatArea <= 0.0) {
                $mirrored++;
            }
        }
        self::assertLessThan(1e-6, $worst, 'edge length error in texels');
        self::assertSame(0, $mirrored);
    }

    public function testWithoutRotationTheTextureAxesAreTheProjectionAxes(): void
    {
        $mesh = self::mesh('cluster');
        $atlas = ChartAtlas::build($mesh['positions'], $mesh['indices'], 300.0, new ChartAtlasOptions(rotation: ChartRotation::None));

        $worst = 0.0;
        foreach ($atlas->faceAxis as $face => $facing) {
            [$iu, $iv] = ChartAtlas::plane(intdiv($facing, 2));
            $t = self::triangle($atlas, $face);
            $a = $mesh['indices'][$face * 3];
            $b = $mesh['indices'][$face * 3 + 1];
            $worst = max(
                $worst,
                abs(($t[2] - $t[0]) - ($mesh['positions'][$b * 3 + $iu] - $mesh['positions'][$a * 3 + $iu]) * 300.0),
                abs(($t[3] - $t[1]) - ($mesh['positions'][$b * 3 + $iv] - $mesh['positions'][$a * 3 + $iv]) * 300.0),
            );
        }
        self::assertLessThan(1e-6, $worst);
    }

    #[DataProvider('layouts')]
    public function testTheSameInputGivesTheSameAtlas(string $name, float $density, ChartAtlasOptions $options): void
    {
        $mesh = self::mesh($name);

        self::assertEquals(
            ChartAtlas::build($mesh['positions'], $mesh['indices'], $density, $options),
            ChartAtlas::build($mesh['positions'], $mesh['indices'], $density, $options),
        );
    }

    /** @return iterable<string, array{0: string, 1: float, 2: float}> */
    public static function curved(): iterable
    {
        yield 'torus' => ['torus', 600.0, 0.55];
        yield 'capsule' => ['capsule', 900.0, 0.55];
        yield 'cluster of tori, capsules and spheres' => ['cluster', 600.0, 0.55];
        yield 'flat ring' => ['ring', 600.0, 0.5];
    }

    #[DataProvider('curved')]
    public function testCurvedMeshesFillTheirPage(string $name, float $density, float $least): void
    {
        $mesh = self::mesh($name);
        $atlas = ChartAtlas::build($mesh['positions'], $mesh['indices'], $density);

        self::assertSame($density, $atlas->density);
        $covered = self::coveredTexels($atlas) / ($atlas->width * $atlas->height);
        self::assertGreaterThanOrEqual($least, $covered, sprintf('coverage %.3f on %dx%d', $covered, $atlas->width, $atlas->height));
        self::assertEqualsWithDelta($covered, $atlas->coverage, 0.03, 'reported coverage');
    }

    public function testAMostlyEmptyBoxIsSplit(): void
    {
        $mesh = self::mesh('ring');
        $whole = ChartAtlas::build($mesh['positions'], $mesh['indices'], 600.0, new ChartAtlasOptions(minFill: 0.0));
        $split = ChartAtlas::build($mesh['positions'], $mesh['indices'], 600.0);

        self::assertSame(1, $whole->chartCount);
        self::assertGreaterThan(1, $split->chartCount);
        self::assertLessThan($whole->width * $whole->height, $split->width * $split->height);
    }

    public function testAChartWiderThanThePageIsCutInsteadOfShrunk(): void
    {
        $mesh = AtlasTestMeshes::strip(3.0, 0.05, 60);
        $atlas = ChartAtlas::build($mesh['positions'], $mesh['indices'], 1000.0, new ChartAtlasOptions(maxSize: 1024));

        self::assertSame(1000.0, $atlas->density);
        self::assertGreaterThanOrEqual(3, $atlas->chartCount);
        self::assertLessThanOrEqual(1024, max($atlas->width, $atlas->height));
    }

    public function testTheDensityDropsOnlyAsFarAsTheLargestPageForces(): void
    {
        $mesh = self::mesh('cluster');
        $atlas = ChartAtlas::build($mesh['positions'], $mesh['indices'], 2000.0, new ChartAtlasOptions(maxSize: 512));

        self::assertSame(2000.0, $atlas->requestedDensity);
        self::assertLessThan(2000.0, $atlas->density);
        self::assertSame(512, max($atlas->width, $atlas->height));
        // Not shrunk further than needed: given all the room it likes, the same density takes
        // nearly the whole largest page.
        $free = ChartAtlas::build($mesh['positions'], $mesh['indices'], $atlas->density);
        self::assertGreaterThan(0.85 * 512 * 512, $free->width * $free->height);
        self::assertGreaterThanOrEqual(0.4, self::coveredTexels($atlas) / ($atlas->width * $atlas->height));
    }

    public function testAFarTooHighDensityDoesNotShredTheCharts(): void
    {
        $mesh = self::mesh('torus');
        $sane = ChartAtlas::build($mesh['positions'], $mesh['indices'], 600.0);
        $atlas = ChartAtlas::build($mesh['positions'], $mesh['indices'], 1_000_000.0, new ChartAtlasOptions(maxSize: 256));

        self::assertLessThan(1_000_000.0, $atlas->density);
        self::assertLessThan(3 * $sane->chartCount, $atlas->chartCount);
        self::assertGreaterThanOrEqual(0.35, self::coveredTexels($atlas) / (256 * 256));
    }

    public function testMoreChartsThanTheLargestPageHoldsIsAnError(): void
    {
        $parts = [];
        for ($i = 0; $i < 40; $i++) {
            $parts[] = AtlasTestMeshes::strip(0.1, 0.1, 1);
        }
        $mesh = AtlasTestMeshes::join($parts);

        $this->expectException(\RuntimeException::class);
        ChartAtlas::build($mesh['positions'], $mesh['indices'], 100.0, new ChartAtlasOptions(maxSize: 32));
    }

    public function testAnEmptyMeshGivesAnEmptyAtlas(): void
    {
        foreach (AtlasPageShape::cases() as $shape) {
            $atlas = ChartAtlas::build([], [], 100.0, new ChartAtlasOptions(shape: $shape));

            self::assertSame([], $atlas->indices);
            self::assertSame(0, $atlas->chartCount);
            self::assertGreaterThan(0, $atlas->width);
        }
    }

    public function testDegenerateTrianglesAreKept(): void
    {
        $positions = [0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 2.0, 0.0, 0.0, 0.0, 1.0, 0.0];
        $atlas = ChartAtlas::build($positions, [0, 1, 2, 0, 1, 3, 2, 2, 2], 100.0);

        self::assertCount(9, $atlas->indices);
        foreach ($atlas->uvs as $value) {
            self::assertTrue($value >= 0.0 && $value <= 1.0);
        }
    }

    /** @return iterable<string, array{0: array<float>, 1: array<int>, 2: float}> */
    public static function badInput(): iterable
    {
        $triangle = [0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 1.0, 0.0];
        yield 'incomplete triangle' => [$triangle, [0, 1], 100.0];
        yield 'incomplete vertex' => [[0.0, 0.0], [], 100.0];
        yield 'index past the end' => [$triangle, [0, 1, 3], 100.0];
        yield 'negative index' => [$triangle, [0, 1, -1], 100.0];
        yield 'density of zero' => [$triangle, [0, 1, 2], 0.0];
        yield 'infinite density' => [$triangle, [0, 1, 2], INF];
        yield 'position not a number' => [[NAN, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 1.0, 0.0], [0, 1, 2], 100.0];
    }

    /**
     * @param list<float> $positions
     * @param list<int> $indices
     */
    #[DataProvider('badInput')]
    public function testBadInputIsRefused(array $positions, array $indices, float $density): void
    {
        $this->expectException(InvalidArgumentException::class);
        ChartAtlas::build($positions, $indices, $density);
    }

    public function testBadOptionsAreRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ChartAtlasOptions(maxSize: 1000, shape: AtlasPageShape::PowerOfTwo);
    }

    /** @return Mesh */
    private static function mesh(string $name): array
    {
        return match ($name) {
            'torus' => AtlasTestMeshes::torus(0.4, 0.12, 96, 48),
            'capsule' => AtlasTestMeshes::capsule(0.12, 0.4, 0.6, 0.7, 0.4, 32, 48),
            'ring' => AtlasTestMeshes::ring(0.5, 0.44, 160),
            'spiky' => AtlasTestMeshes::spiky(),
            default => AtlasTestMeshes::cluster(),
        };
    }

    /** @return array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float} corners of a face in page texels */
    private static function triangle(ChartAtlasResult $atlas, int $face): array
    {
        $a = $atlas->indices[$face * 3];
        $b = $atlas->indices[$face * 3 + 1];
        $c = $atlas->indices[$face * 3 + 2];

        return [
            $atlas->uvs[$a * 2] * $atlas->width, $atlas->uvs[$a * 2 + 1] * $atlas->height,
            $atlas->uvs[$b * 2] * $atlas->width, $atlas->uvs[$b * 2 + 1] * $atlas->height,
            $atlas->uvs[$c * 2] * $atlas->width, $atlas->uvs[$c * 2 + 1] * $atlas->height,
        ];
    }

    /** Texels whose centre lies inside a triangle. */
    private static function coveredTexels(ChartAtlasResult $atlas): int
    {
        $covered = [];
        foreach (array_keys($atlas->faceAxis) as $face) {
            $t = self::triangle($atlas, $face);
            for ($y = (int) floor(min($t[1], $t[3], $t[5])), $end = (int) ceil(max($t[1], $t[3], $t[5])); $y <= $end; $y++) {
                for ($x = (int) floor(min($t[0], $t[2], $t[4])), $last = (int) ceil(max($t[0], $t[2], $t[4])); $x <= $last; $x++) {
                    if (self::distance($t, $x + 0.5, $y + 0.5) <= 1e-7) {
                        $covered[$y * $atlas->width + $x] = true;
                    }
                }
            }
        }

        return count($covered);
    }

    /** @param array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float} $t */
    private static function distance(array $t, float $x, float $y): float
    {
        $signs = [];
        $nearest = INF;
        foreach ([[0, 2], [2, 4], [4, 0]] as [$a, $b]) {
            $ex = $t[$b] - $t[$a];
            $ey = $t[$b + 1] - $t[$a + 1];
            $px = $x - $t[$a];
            $py = $y - $t[$a + 1];
            $signs[] = $ex * $py - $ey * $px;
            $length = $ex * $ex + $ey * $ey;
            $along = $length > 0.0 ? max(0.0, min(1.0, ($px * $ex + $py * $ey) / $length)) : 0.0;
            $nearest = min($nearest, hypot($px - $along * $ex, $py - $along * $ey));
        }
        $area = ($t[2] - $t[0]) * ($t[5] - $t[1]) - ($t[4] - $t[0]) * ($t[3] - $t[1]);
        if (abs($area) > 1e-12 && (min($signs) >= 0.0 || max($signs) <= 0.0)) {
            return 0.0;
        }

        return $nearest;
    }
}
