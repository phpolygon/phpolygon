<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\TestCase;
use PHPolygon\Math\Mat4;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\DrawMeshInstanced;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\OpaqueDrawOrder;
use PHPolygon\Rendering\OpaqueRuns;
use PHPolygon\Rendering\Quality\ShadingRate;

/**
 * Runs of the sorted opaque list: what a run is, where it ends, which materials may take
 * the short bodies.
 */
final class OpaqueRunsTest extends TestCase
{
    protected function setUp(): void
    {
        MaterialRegistry::clear();
        MaterialRegistry::register('red', new Material(albedo: new Color(1.0, 0.0, 0.0)));
        MaterialRegistry::register('blue', new Material(albedo: new Color(0.0, 0.0, 1.0)));
    }

    protected function tearDown(): void
    {
        MaterialRegistry::clear();
    }

    private static function instanced(string $mesh, string $material): DrawMeshInstanced
    {
        return new DrawMeshInstanced($mesh, $material, [Mat4::identity()]);
    }

    public function testASortedListGroupsIntoRunsOfOneMaterialAndMesh(): void
    {
        $cmds = [
            new DrawMesh('box', 'red', Mat4::translation(1.0, 0.0, 0.0)),
            new DrawMesh('ball', 'blue', Mat4::translation(2.0, 0.0, 0.0)),
            new DrawMesh('box', 'red', Mat4::translation(3.0, 0.0, 0.0)),
            new DrawMesh('box', 'blue', Mat4::translation(4.0, 0.0, 0.0)),
            new DrawMesh('box', 'red', Mat4::translation(5.0, 0.0, 0.0)),
            self::instanced('box', 'red'),
        ];
        $sorted = OpaqueDrawOrder::sort($cmds, false);

        $runs = OpaqueRuns::group($sorted);

        // blue/ball, blue/box, red/box x3 (single), red/box instanced: the batch is a run of its own kind.
        self::assertSame(array_sum(array_column($runs, 1)), count($sorted));
        self::assertCount(4, $runs);
        foreach ($runs as [$first, $length]) {
            for ($i = $first + 1; $i < $first + $length; $i++) {
                self::assertTrue(OpaqueRuns::continues($sorted[$i - 1], $sorted[$i]));
            }
        }
        $lengths = array_column($runs, 1);
        sort($lengths);
        self::assertSame([1, 1, 1, 3], $lengths);
    }

    public function testAnEmptyListHasNoRuns(): void
    {
        self::assertSame([], OpaqueRuns::group([]));
    }

    public function testAMovedDrawDoesNotContinueAStaticRun(): void
    {
        $static = new DrawMesh('box', 'red', Mat4::identity());
        $moved = new DrawMesh('box', 'red', Mat4::identity(), prevModelMatrix: Mat4::translation(1.0, 0.0, 0.0));
        $sorted = OpaqueDrawOrder::sort([$moved, $static, $moved], true);

        $runs = OpaqueRuns::group($sorted);

        self::assertCount(2, $runs);
        // Static first, then the two moved draws: the flag flips once.
        self::assertSame([[0, 1], [1, 2]], $runs);
    }

    public function testMaterialsWithPerDrawWorkKeepTheFullPath(): void
    {
        $plain = new Material(albedo: new Color(1.0, 1.0, 1.0));
        self::assertTrue(OpaqueRuns::singleMaySkip($plain, true, false));
        self::assertTrue(OpaqueRuns::instancedMaySkip($plain));

        self::assertFalse(OpaqueRuns::singleMaySkip($plain, false, false), 'textures are rebound per draw without the texture skip');
        self::assertFalse(OpaqueRuns::singleMaySkip($plain, true, true), 'per-draw parameters ride along');

        $fur = new Material(albedo: new Color(1.0, 1.0, 1.0), furLength: 0.1);
        self::assertFalse(OpaqueRuns::singleMaySkip($fur, true, false));
        self::assertFalse(OpaqueRuns::instancedMaySkip($fur));

        $tess = new Material(albedo: new Color(1.0, 1.0, 1.0), tessellation: 2.0);
        self::assertFalse(OpaqueRuns::singleMaySkip($tess, true, false));
        self::assertFalse(OpaqueRuns::instancedMaySkip($tess));

        $rate = new Material(albedo: new Color(1.0, 1.0, 1.0), shadingRate: ShadingRate::Half);
        self::assertFalse(OpaqueRuns::singleMaySkip($rate, true, false));
        self::assertFalse(OpaqueRuns::instancedMaySkip($rate));
    }
}
