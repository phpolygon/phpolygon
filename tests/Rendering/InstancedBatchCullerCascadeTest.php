<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Rendering;

use PHPUnit\Framework\TestCase;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\BatchBounds;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\DrawMeshInstanced;
use PHPolygon\Rendering\InstancedBatchCuller;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\ProcModeRegistry;
use PHPolygon\Rendering\SunCasterVolume;

/**
 * InstancedBatchCuller::cascadeMask(): the cascades of the sun shadow a batch
 * is sent to - against each cascade's own light volume, and optionally by the
 * size of one instance in that cascade's texels.
 */
final class InstancedBatchCullerCascadeTest extends TestCase
{
    private const array SIZES = [15.0, 50.0, 150.0];

    private InstancedBatchCuller $culler;

    protected function setUp(): void
    {
        putenv('PHPOLYGON_NO_CULL');
        MeshRegistry::clear();
        MaterialRegistry::clear();
        ProcModeRegistry::clear();
        BatchBounds::clearCache();
        MeshRegistry::register('box', BoxMesh::generate(1.0, 1.0, 1.0));
        MaterialRegistry::register('stone', new Material(albedo: new Color(0.5, 0.5, 0.5)));
        MaterialRegistry::register('leaves', new Material(albedo: new Color(0.2, 0.5, 0.2), foliageWind: true));
        $this->culler = new InstancedBatchCuller();
        $this->culler->beginFrame();
    }

    protected function tearDown(): void
    {
        putenv('PHPOLYGON_NO_CULL');
        MeshRegistry::clear();
        MaterialRegistry::clear();
        ProcModeRegistry::clear();
        BatchBounds::clearCache();
    }

    /** @return list<list<array{0: float, 1: float, 2: float, 3: float}>> */
    private static function cascadePlanes(): array
    {
        $out = [];
        foreach (self::SIZES as $size) {
            $planes = SunCasterVolume::planes(new Vec3(0.0, -1.0, 0.0), new Vec3(0.0, 0.0, 0.0), $size, 2048);
            self::assertNotNull($planes);
            $out[] = $planes;
        }

        return $out;
    }

    private static function box(float $x, float $z, float $scale = 1.0, string $material = 'stone'): DrawMeshInstanced
    {
        $m = Mat4::translation($x, 0.0, $z)->multiply(Mat4::scaling($scale, $scale, $scale));

        return DrawMeshInstanced::flat('box', $material, $m->toArray(), 1, isStatic: true, staticKey: "b$x/$z/$scale/$material");
    }

    public function testBatchGoesOnlyToTheCascadesItReaches(): void
    {
        $planes = self::cascadePlanes();
        self::assertSame(0b111, $this->culler->cascadeMask(self::box(0.0, 0.0), $planes, 1.0), 'at the centre: all three');
        self::assertSame(0b110, $this->culler->cascadeMask(self::box(30.0, 0.0), $planes, 1.0), '30 m out: not the 15 m cascade');
        self::assertSame(0b100, $this->culler->cascadeMask(self::box(100.0, 0.0), $planes, 1.0), '100 m out: only the largest');
        self::assertSame(0, $this->culler->cascadeMask(self::box(600.0, 0.0), $planes, 1.0), 'beyond every cascade: none');

        self::assertSame(['tested' => 4, 'dropped' => 0 + 1 + 2 + 3], $this->culler->cascadeCullStats());
        self::assertSame(1, $this->culler->stats()['culledShadow'], 'a batch that reaches no cascade is a shadow-culled caster');
    }

    public function testMarginKeepsABatchJustOutsideACascade(): void
    {
        $planes = self::cascadePlanes();
        // Unit box (derived sphere radius 1.5) centred 16.7 m out: its sphere crosses the 15 m cascade's edge only with a margin.
        $edge = self::box(16.7, 0.0);
        self::assertSame(0b110, $this->culler->cascadeMask($edge, $planes, 0.0));
        self::assertSame(0b111, $this->culler->cascadeMask($edge, $planes, 1.0));
    }

    public function testMinimumProjectedSizeDropsSmallInstancesFromCoarseCascades(): void
    {
        $planes = self::cascadePlanes();
        // Texel = 2 x half extent / 2048: 0.0146 / 0.0488 / 0.146 m. A unit box (2r ~ 1.7 m) spans ~118 / 35 / 12 texels.
        $texel = array_map(static fn (float $s): float => 2.0 * $s / 2048.0, self::SIZES);
        $box = self::box(0.0, 0.0);

        self::assertSame(0b111, $this->culler->cascadeMask($box, $planes, 1.0, $texel, []), 'off: no size test');
        self::assertSame(0b011, $this->culler->cascadeMask($box, $planes, 1.0, $texel, [0.0, 20.0, 20.0]), '12 texels < 20 in the largest cascade only');
        self::assertSame(0b001, $this->culler->cascadeMask($box, $planes, 1.0, $texel, [0.0, 40.0, 40.0]), '35 texels < 40 in the middle one too');
        self::assertSame(0b111, $this->culler->cascadeMask(self::box(0.0, 0.0, 4.0), $planes, 1.0, $texel, [0.0, 40.0, 40.0]), 'a box four times as large is big enough everywhere');
        self::assertSame(0, $this->culler->cascadeMask($box, $planes, 1.0, $texel, [500.0, 500.0, 500.0]), 'too small for every cascade: none');
    }

    public function testBatchWithoutASphereIsDrawnEverywhere(): void
    {
        $planes = self::cascadePlanes();
        // Swaying foliage may leave its mesh extent: it has no derived sphere.
        self::assertSame(0b111, $this->culler->cascadeMask(self::box(600.0, 0.0, 1.0, 'leaves'), $planes, 1.0));
        $explicit = new DrawMeshInstanced('box', 'stone', [Mat4::translation(600.0, 0.0, 0.0)], bounds: \PHPolygon\Rendering\BatchBounds::unbounded());
        self::assertSame(0b111, $this->culler->cascadeMask($explicit, $planes, 1.0));
        self::assertSame(['tested' => 0, 'dropped' => 0], $this->culler->cascadeCullStats());
    }

    public function testNoCullSwitchSendsEverythingEverywhere(): void
    {
        putenv('PHPOLYGON_NO_CULL=1');
        $this->culler->beginFrame();
        self::assertSame(0b111, $this->culler->cascadeMask(self::box(600.0, 0.0), self::cascadePlanes(), 1.0));
    }

    public function testBatchCanBeSizedFromEveryStorageMode(): void
    {
        $planes = self::cascadePlanes();
        $texel = array_map(static fn (float $s): float => 2.0 * $s / 2048.0, self::SIZES);
        $m = Mat4::translation(0.0, 0.0, 0.0);
        $modes = [
            'flat' => DrawMeshInstanced::flat('box', 'stone', $m->toArray(), 1, isStatic: true, staticKey: 'f'),
            'packed' => DrawMeshInstanced::packed('box', 'stone', pack('f*', ...$m->toArray()), 1, isStatic: true),
            'mat4' => new DrawMeshInstanced('box', 'stone', [$m], isStatic: true, staticKey: 'm'),
        ];
        foreach ($modes as $name => $cmd) {
            self::assertSame(0b011, $this->culler->cascadeMask($cmd, $planes, 1.0, $texel, [0.0, 0.0, 20.0]), $name);
        }
    }
}
