<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPolygon\Math\Mat4;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\DrawMeshInstanced;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\OpaqueDrawOrder;
use PHPolygon\Rendering\OpaqueDrawOrderCache;
use PHPolygon\Rendering\ProcModeRegistry;
use PHPolygon\Rendering\ProcModeShaderRegistry;
use PHPolygon\Rendering\ShaderProfiles;
use PHPUnit\Framework\TestCase;

/**
 * The cached opaque order is OpaqueDrawOrder::sort() over any run of frames: same tuples in the same order holding
 * THIS frame's command objects, same reactive flag, whatever changed between the frames.
 */
final class OpaqueDrawOrderCacheTest extends TestCase
{
    protected function setUp(): void
    {
        MaterialRegistry::clear();
        foreach (['oc_a', 'oc_b', 'oc_ab', 'oc_a_b', 'oc_cut', '10', '9'] as $id) {
            MaterialRegistry::register($id, new Material(albedo: new Color(0.5, 0.5, 0.5)));
        }
        MaterialRegistry::register('oc_cut', new Material(albedo: new Color(0.5, 0.5, 0.5), alphaCutoff: 0.5));
        MaterialRegistry::register('oc_glass', new Material(albedo: new Color(0.5, 0.5, 0.5), alpha: 0.5));
        MaterialRegistry::register('oc_react', new Material(albedo: new Color(0.5, 0.5, 0.5), reactive: 0.5));
    }

    protected function tearDown(): void
    {
        ProcModeRegistry::clear();
        ProcModeShaderRegistry::clear();
        ShaderProfiles::clear();
        MaterialRegistry::clear();
    }

    /**
     * @param list<array{0: string, 1: string, 2: bool, 3: bool}> $spec material, mesh, instanced, moved
     * @return list<object>
     */
    private static function frame(array $spec): array
    {
        $commands = [new SetCamera(Mat4::identity(), Mat4::identity())];
        foreach ($spec as [$material, $mesh, $instanced, $moved]) {
            $commands[] = $instanced
                ? DrawMeshInstanced::flat($mesh, $material, array_fill(0, 16, 0.0), 1)
                : new DrawMesh($mesh, $material, Mat4::identity(), prevModelMatrix: $moved ? Mat4::identity() : null);
        }

        return $commands;
    }

    /** @return list<array{0: string, 1: string, 2: bool, 3: bool}> */
    private static function randomSpec(int $count): array
    {
        $materials = ['oc_a', 'oc_b', 'oc_ab', 'oc_a_b', 'oc_cut', 'oc_glass', 'oc_react', 'oc_missing'];
        $meshes = ['box', 'box_2', 'b', 'cyl'];
        $spec = [];
        for ($i = 0; $i < $count; $i++) {
            $spec[] = [$materials[mt_rand(0, 7)], $meshes[mt_rand(0, 3)], mt_rand(0, 2) === 0, mt_rand(0, 3) === 0];
        }

        return $spec;
    }

    private function assertSameAsReference(OpaqueDrawOrderCache $cache, array $commands, bool $motion, string $label): void
    {
        $expectedReactive = null;
        $expected = OpaqueDrawOrder::sort($commands, $motion, $expectedReactive);
        $actualReactive = null;
        $actual = $cache->sort($commands, $motion, $actualReactive);

        self::assertSame($expectedReactive, $actualReactive, "{$label}: reactive");
        self::assertCount(count($expected), $actual, "{$label}: count");
        foreach ($expected as $i => $tuple) {
            self::assertSame($tuple[0], $actual[$i][0], "{$label}: material at {$i}");
            self::assertSame($tuple[1], $actual[$i][1], "{$label}: mesh at {$i}");
            self::assertSame($tuple[2], $actual[$i][2], "{$label}: command object at {$i}");
            self::assertSame($tuple[3], $actual[$i][3], "{$label}: material object at {$i}");
            self::assertSame($tuple[4], $actual[$i][4], "{$label}: moved at {$i}");
        }
    }

    public function testRandomFrameSequencesMatchTheReferenceWithAndWithoutMotion(): void
    {
        mt_srand(21);
        foreach ([false, true] as $motion) {
            $cache = new OpaqueDrawOrderCache();
            $spec = self::randomSpec(120);
            for ($f = 0; $f < 30; $f++) {
                // Most frames repeat the key sequence with fresh command objects; some change a few draws, some drop or add.
                $roll = mt_rand(0, 5);
                if ($roll === 0) {
                    $spec[mt_rand(0, count($spec) - 1)] = self::randomSpec(1)[0];
                } elseif ($roll === 1) {
                    array_splice($spec, mt_rand(0, count($spec)), 0, [self::randomSpec(1)[0]]);
                } elseif ($roll === 2) {
                    array_splice($spec, mt_rand(0, count($spec) - 1), 1);
                }
                $this->assertSameAsReference($cache, self::frame($spec), $motion, "frame {$f}" . ($motion ? ' motion' : ''));
            }
        }
    }

    public function testNumericIdsKeepTheComparatorOrderAcrossFrames(): void
    {
        $cache = new OpaqueDrawOrderCache();
        foreach ([0, 1, 2] as $f) {
            $commands = [];
            foreach (['10', '9', '1e1', 'oc_a', '10', '9'] as $i => $material) {
                $commands[] = new DrawMesh('m' . ($i % 2), $material, Mat4::identity());
            }
            $this->assertSameAsReference($cache, $commands, false, "numeric frame {$f}");
        }
    }

    public function testAnUnchangedKeySequenceIsAHitAndAChangedOneIsAMiss(): void
    {
        $cache = new OpaqueDrawOrderCache();
        $spec = [['oc_b', 'box', false, false], ['oc_a', 'box', false, false], ['oc_a', 'cyl', true, false], ['oc_glass', 'box', false, false]];

        $cache->sort(self::frame($spec), false);
        self::assertSame(['hits' => 0, 'misses' => 1], $cache->stats());
        $cache->sort(self::frame($spec), false);
        $cache->sort(self::frame($spec), false);
        self::assertSame(['hits' => 2, 'misses' => 1], $cache->stats(), 'fresh command objects, same keys');

        $spec[1][1] = 'cyl';
        $cache->sort(self::frame($spec), false);
        self::assertSame(['hits' => 2, 'misses' => 2], $cache->stats(), 'a mesh changed');

        $cache->sort(self::frame($spec), true);
        self::assertSame(['hits' => 2, 'misses' => 3], $cache->stats(), 'motion changes what "moved" means');
    }

    public function testAMaterialReplacedBetweenFramesIsSeen(): void
    {
        $cache = new OpaqueDrawOrderCache();
        $spec = [['oc_b', 'box', false, false], ['oc_a', 'box', false, false], ['oc_glass', 'box', false, false]];
        $this->assertSameAsReference($cache, self::frame($spec), false, 'before');
        // The glass becomes opaque, the opaque one becomes glass: the draws joining the opaque pass change.
        MaterialRegistry::register('oc_glass', new Material(albedo: new Color(0.5, 0.5, 0.5)));
        MaterialRegistry::register('oc_a', new Material(albedo: new Color(0.5, 0.5, 0.5), alpha: 0.4));
        $this->assertSameAsReference($cache, self::frame($spec), false, 'after');
        // A reactive material turning up flips the flag.
        MaterialRegistry::register('oc_b', new Material(albedo: new Color(0.5, 0.5, 0.5), reactive: 0.7));
        $this->assertSameAsReference($cache, self::frame($spec), true, 'reactive');
        // Material removed altogether.
        MaterialRegistry::clear();
        $this->assertSameAsReference($cache, self::frame($spec), false, 'cleared');
    }

    public function testVariantsProfilesAndModeMappingsInvalidateTheMemo(): void
    {
        $cache = new OpaqueDrawOrderCache();
        $spec = [['oc_b', 'box', false, false], ['oc_sea', 'box', false, false], ['oc_a', 'box', false, false], ['oc_cut', 'box', false, false]];
        MaterialRegistry::register('oc_sea', new Material(albedo: new Color(0.1, 0.3, 0.6)));
        $this->assertSameAsReference($cache, self::frame($spec), false, 'plain');

        ProcModeRegistry::map('oc_sea', 14);
        ProcModeShaderRegistry::defineVariant('oc_water', [14]);
        $this->assertSameAsReference($cache, self::frame($spec), false, 'a variant owns the sea');

        ProcModeShaderRegistry::clear();
        ProcModeShaderRegistry::defineVariant('oc_water', [14], keepOrder: true);
        $this->assertSameAsReference($cache, self::frame($spec), false, 'keepOrder variant');

        ProcModeRegistry::clear();
        $this->assertSameAsReference($cache, self::frame($spec), false, 'mapping cleared');

        ShaderProfiles::register('oc_profile', [], ['oc_a']);
        $this->assertSameAsReference($cache, self::frame($spec), false, 'a profile for oc_a');
    }

    public function testTheOrderHoldsThisFramesCommandsNotTheCachedOnes(): void
    {
        $cache = new OpaqueDrawOrderCache();
        $spec = [['oc_b', 'box', false, false], ['oc_a', 'box', false, false]];
        $first = self::frame($spec);
        $cache->sort($first, false);
        $second = self::frame($spec);
        $order = $cache->sort($second, false);

        self::assertSame(1, $cache->stats()['hits']);
        foreach ($order as $tuple) {
            self::assertContains($tuple[2], $second);
            self::assertNotContains($tuple[2], $first);
        }
    }
}
