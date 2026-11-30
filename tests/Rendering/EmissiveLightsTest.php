<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\TestCase;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Mat4;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\DrawMeshInstanced;
use PHPolygon\Rendering\EmissiveLights;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;

final class EmissiveLightsTest extends TestCase
{
    public function testEmissiveDrawsBecomePointLightsInTheirColour(): void
    {
        MeshRegistry::clear();
        MaterialRegistry::clear();
        MeshRegistry::register('tube', BoxMesh::generate(0.1, 2.0, 0.1));
        MaterialRegistry::register('neon', new Material(albedo: new Color(0.0, 0.0, 0.0), emission: new Color(0.2, 2.0, 1.8)));
        MaterialRegistry::register('dim', new Material(albedo: new Color(0.5, 0.5, 0.5), emission: new Color(0.1, 0.1, 0.1)));
        MaterialRegistry::register('plain', new Material(albedo: new Color(0.5, 0.5, 0.5)));
        $draws = [
            new DrawMesh('tube', 'neon', Mat4::translation(3.0, 1.0, -2.0)),
            new DrawMesh('tube', 'dim', Mat4::translation(0.0, 0.0, 0.0)),
            new DrawMesh('tube', 'plain', Mat4::translation(1.0, 0.0, 0.0)),
            new DrawMesh('tube', 'neon', Mat4::translation(-4.0, 1.0, 0.0)->multiply(Mat4::scaling(2.0, 2.0, 2.0))),
        ];
        $lights = EmissiveLights::fromDraws($draws, 1.0);
        self::assertCount(2, $lights, 'only the two neon draws light anything');
        // The larger (scaled) tube is the stronger light and comes first.
        self::assertSame(-4.0, round($lights[0]->position->x, 3));
        self::assertGreaterThan($lights[1]->intensity, $lights[0]->intensity);
        self::assertEqualsWithDelta(1.0, max($lights[1]->color->r, $lights[1]->color->g, $lights[1]->color->b), 1e-6);
        self::assertGreaterThan($lights[1]->color->r * 4.0, $lights[1]->color->g, 'the light is the tube\'s cyan');
        self::assertCount(1, EmissiveLights::fromDraws($draws, 1.0, max: 1));
        MaterialRegistry::clear();
        MeshRegistry::clear();
    }

    protected function setUp(): void
    {
        MeshRegistry::clear();
        MaterialRegistry::clear();
        EmissiveLights::clearCache();
        MeshRegistry::register('tube', BoxMesh::generate(0.1, 2.0, 0.1));
        MaterialRegistry::register('neon', new Material(albedo: new Color(0.0, 0.0, 0.0), emission: new Color(0.2, 2.0, 1.8)));
        MaterialRegistry::register('plain', new Material(albedo: new Color(0.5, 0.5, 0.5)));
    }

    protected function tearDown(): void
    {
        MaterialRegistry::clear();
        MeshRegistry::clear();
        EmissiveLights::clearCache();
    }

    private static function packedRow(int $n): string
    {
        $out = '';
        for ($i = 0; $i < $n; $i++) {
            $out .= pack('g16', 1, 0, 0, 0, 0, 1, 0, 0, 0, 0, 1, 0, $i * 3.0, 5.0, -2.0, 1.0);
        }

        return $out;
    }

    public function testAnInstancedBatchLightsEveryInstanceUpToTheCap(): void
    {
        $batch = DrawMeshInstanced::packed('tube', 'neon', self::packedRow(5), 5);
        $lights = EmissiveLights::fromDraws([$batch], 1.0, maxPerBatch: 16);
        self::assertCount(5, $lights);
        $xs = array_map(static fn ($l): float => round($l->position->x, 3), $lights);
        sort($xs);
        self::assertSame([0.0, 3.0, 6.0, 9.0, 12.0], $xs);
        self::assertSame(5.0, round($lights[0]->position->y, 3));
        self::assertCount(0, EmissiveLights::fromDraws([DrawMeshInstanced::packed('tube', 'plain', self::packedRow(5), 5)], 1.0, maxPerBatch: 16));
        self::assertCount(0, EmissiveLights::fromDraws([$batch], 1.0), 'instanced batches are off by default');
    }

    public function testALargeBatchIsSampledEvenlyNotFromTheFront(): void
    {
        $batch = DrawMeshInstanced::packed('tube', 'neon', self::packedRow(1000), 1000);
        $lights = EmissiveLights::fromDraws([$batch], 1.0, max: 100, maxPerBatch: 10);
        self::assertCount(10, $lights);
        $xs = array_map(static fn ($l): float => $l->position->x, $lights);
        self::assertGreaterThan(2000.0, max($xs), 'reaches the far end of the batch: ' . json_encode($xs));
    }

    public function testInstanceScaleAndRotationMoveAndSizeTheLight(): void
    {
        // Scaled 3x and moved: the light sits at the transformed local centre with the larger size.
        $m = Mat4::translation(10.0, 2.0, 0.0)->multiply(Mat4::scaling(3.0, 3.0, 3.0));
        $one = DrawMeshInstanced::flat('tube', 'neon', $m->toArray(), 1);
        $ref = EmissiveLights::fromDraws([new DrawMesh('tube', 'neon', $m)], 1.0);
        $got = EmissiveLights::fromDraws([$one], 1.0, maxPerBatch: 4);
        self::assertCount(1, $got);
        self::assertEqualsWithDelta($ref[0]->position->x, $got[0]->position->x, 1e-5);
        self::assertEqualsWithDelta($ref[0]->position->y, $got[0]->position->y, 1e-5);
        self::assertEqualsWithDelta($ref[0]->intensity, $got[0]->intensity, 1e-5);
        self::assertEqualsWithDelta($ref[0]->radius, $got[0]->radius, 1e-5);
        self::assertEqualsWithDelta($ref[0]->intensity, EmissiveLights::fromDraws([new DrawMeshInstanced('tube', 'neon', [$m])], 1.0, maxPerBatch: 4)[0]->intensity, 1e-5);
    }

    public function testAPackedBatchWithAKeyIsMemoisedAndNoticesChanges(): void
    {
        $a = new DrawMeshInstanced('tube', 'neon', [], false, 3, [], self::packedRow(3), staticKey: 'cell|tube|neon');
        $first = EmissiveLights::fromDraws([$a], 1.0, maxPerBatch: 4);
        $again = EmissiveLights::fromDraws([new DrawMeshInstanced('tube', 'neon', [], false, 3, [], self::packedRow(3), staticKey: 'cell|tube|neon')], 1.0, maxPerBatch: 4);
        self::assertSame($first[0], $again[0], 'the very same light objects: nothing was recomputed');

        $moved = self::packedRow(3);
        $moved = substr_replace($moved, pack('g', 99.0), 12 * 4, 4);
        $changed = EmissiveLights::fromDraws([new DrawMeshInstanced('tube', 'neon', [], false, 3, [], $moved, staticKey: 'cell|tube|neon')], 1.0, maxPerBatch: 4);
        self::assertContains(99.0, array_map(static fn ($l): float => round($l->position->x, 3), $changed));
    }
}
