<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Character;

use PHPolygon\Character\HeadSpec;
use PHPolygon\Character\HumanoidKit;
use PHPolygon\Character\HumanoidSpec;
use PHPolygon\Geometry\MeshData;
use PHPolygon\Geometry\MeshRegistry;
use PHPUnit\Framework\TestCase;

final class HumanoidKitTest extends TestCase
{
    protected function setUp(): void
    {
        MeshRegistry::clear();
    }

    protected function tearDown(): void
    {
        MeshRegistry::clear();
    }

    public function testEveryBuiltInPartGeneratesAMesh(): void
    {
        $kit = new HumanoidKit();
        self::assertCount(24, $kit->ids());
        foreach ($kit->ids() as $id) {
            $mesh = $kit->generate($id);
            self::assertGreaterThan(0, $mesh->vertexCount(), $id);
            self::assertNotSame([], $mesh->indices, $id);
            foreach ($mesh->vertices as $v) {
                self::assertTrue(is_finite($v), $id);
            }
        }
    }

    public function testLeftPartsMirrorTheRightOnesUnderAnyPrefix(): void
    {
        $kit = new HumanoidKit(prefix: 'my_figure');
        foreach (HumanoidKit::SIDED as $part) {
            $r = $kit->generate($kit->meshId("{$part}_r"));
            $l = $kit->generate($kit->meshId("{$part}_l"));
            self::assertSame($r->vertexCount(), $l->vertexCount(), $part);
            for ($i = 0, $n = count($r->vertices); $i < $n; $i += 3) {
                self::assertEqualsWithDelta(-$r->vertices[$i], $l->vertices[$i], 1e-12, $part);
                self::assertEqualsWithDelta($r->vertices[$i + 1], $l->vertices[$i + 1], 1e-12, $part);
            }
        }
    }

    public function testSideMinusOneIsTheFiguresOwnRight(): void
    {
        $kit = new HumanoidKit();
        self::assertSame('char_hand_r', $kit->sided(HumanoidKit::HAND, -1));
        self::assertSame('char_hand_l', $kit->sided(HumanoidKit::HAND, 1));

        $this->expectException(\InvalidArgumentException::class);
        $kit->sided(HumanoidKit::TORSO, 1);
    }

    public function testARegisteredMeshWinsOverTheDefault(): void
    {
        $marker = new MeshData([0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 1.0, 0.0], [0.0, 0.0, 1.0, 0.0, 0.0, 1.0, 0.0, 0.0, 1.0], [0.0, 0.0, 1.0, 0.0, 0.0, 1.0], [0, 1, 2]);
        MeshRegistry::register('char_torso', $marker);
        $kit = new HumanoidKit();

        self::assertSame('char_torso', $kit->id(HumanoidKit::TORSO));
        self::assertSame($marker, MeshRegistry::get('char_torso'));
        self::assertFalse(MeshRegistry::has('char_head'));
        $kit->id(HumanoidKit::HEAD);
        self::assertTrue(MeshRegistry::has('char_head'));
    }

    public function testAddedPartsAreListedLastAndLeaveTheOriginalKitAlone(): void
    {
        $base = new HumanoidKit();
        $triangle = new MeshData([0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 1.0, 0.0], [0.0, 0.0, 1.0, 0.0, 0.0, 1.0, 0.0, 0.0, 1.0], [0.0, 0.0, 1.0, 0.0, 0.0, 1.0], [0, 1, 2]);
        $kit = $base->withPart('satchel', static fn (): MeshData => $triangle);

        $ids = $kit->ids();
        self::assertSame('char_satchel', $ids[count($ids) - 1]);
        self::assertSame($triangle, $kit->generate('char_satchel'));
        self::assertNotContains('char_satchel', $base->ids());

        $this->expectException(\InvalidArgumentException::class);
        $base->generate('char_satchel');
    }

    public function testTheSpecShapesTheHead(): void
    {
        $neutral = (new HumanoidKit())->generate('char_head');
        $big = (new HumanoidKit(new HumanoidSpec(head: new HeadSpec(height: 0.32, width: 0.28))))->generate('char_head');

        self::assertEqualsWithDelta(0.125, self::maxY($neutral), 1e-9);
        self::assertEqualsWithDelta(0.16, self::maxY($big), 1e-9);
    }

    /** The default cap lies on the default hair: its top just above it, no tall box over the head. */
    public function testTheDefaultCapSitsCloseOverTheHair(): void
    {
        $kit = new HumanoidKit();
        $gap = self::maxY($kit->generate('char_cap')) - self::maxY($kit->generate('char_hair'));

        self::assertGreaterThan(0.0, $gap);
        self::assertLessThan(0.01, $gap);
    }

    private static function maxY(MeshData $mesh): float
    {
        $max = -INF;
        for ($i = 1, $n = count($mesh->vertices); $i < $n; $i += 3) {
            $max = max($max, $mesh->vertices[$i]);
        }

        return $max;
    }
}
