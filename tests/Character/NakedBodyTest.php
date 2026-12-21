<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Character;

use PHPolygon\Character\BodyProfiles;
use PHPolygon\Character\FigurePart;
use PHPolygon\Character\HumanoidDetail;
use PHPolygon\Character\HumanoidKit;
use PHPolygon\Character\HumanoidLayout;
use PHPolygon\Character\HumanoidSpec;
use PHPolygon\Character\SocketContract;
use PHPolygon\Geometry\MeshData;
use PHPolygon\Geometry\MeshRegistry;
use PHPUnit\Framework\TestCase;

final class NakedBodyTest extends TestCase
{
    /** Triangles of every default part: the default kit must not change when a feature is added. */
    private const array DEFAULT_TRIANGLES = [
        'torso' => 1008, 'pelvis' => 528, 'neck' => 396, 'head' => 560, 'hair' => 480,
        'deltoid_l' => 352, 'deltoid_r' => 352, 'upperarm' => 448, 'forearm' => 416, 'hand_l' => 2150, 'hand_r' => 2150,
        'thigh_l' => 560, 'thigh_r' => 560, 'calf_l' => 560, 'calf_r' => 560, 'foot_l' => 952, 'foot_r' => 952,
        'eye' => 448, 'pupil' => 288, 'eye_glint' => 128, 'brow' => 288, 'nose' => 120, 'mouth' => 176, 'cap' => 512,
    ];

    private static ?HumanoidKit $clothed = null;
    private static ?HumanoidKit $nude = null;

    protected function setUp(): void
    {
        MeshRegistry::clear();
    }

    protected function tearDown(): void
    {
        MeshRegistry::clear();
    }

    private static function clothed(): HumanoidKit
    {
        return self::$clothed ??= new HumanoidKit();
    }

    private static function nude(): HumanoidKit
    {
        return self::$nude ??= new HumanoidKit((new HumanoidSpec())->asNaked());
    }

    public function testTheDefaultKitStaysWhatItWas(): void
    {
        $kit = self::clothed();
        self::assertSame('char', $kit->idPrefix());
        foreach (self::DEFAULT_TRIANGLES as $part => $triangles) {
            self::assertSame($triangles, $kit->generate($kit->meshId($part))->triangleCount(), $part);
        }
    }

    public function testANakedKitHasIdsOfItsOwn(): void
    {
        self::assertSame('char_nude', self::nude()->idPrefix());
        self::assertSame('char_nude_torso', self::nude()->meshId('torso'));
        self::assertSame('torso', self::nude()->partOf('char_nude_torso'));
        // Both look kits live in the one registry side by side.
        $a = self::clothed()->id('foot_r');
        $b = self::nude()->id('foot_r');
        self::assertNotSame($a, $b);
        self::assertNotSame(MeshRegistry::get($a), MeshRegistry::get($b));
        self::assertSame(count(self::clothed()->ids()), count(self::nude()->ids()));
    }

    public function testNamesAndOrderStayAndGarmentsBecomeSkin(): void
    {
        $materials = [
            FigurePart::CHEST => 'm_chest', FigurePart::SHIRT => 'm_shirt', FigurePart::PANTS => 'm_pants', FigurePart::SHOE => 'm_shoe',
            FigurePart::SKIN => 'm_skin', FigurePart::HAIR => 'm_hair', FigurePart::EYE_WHITE => 'm_eye', FigurePart::PUPIL => 'm_pupil',
            FigurePart::GLINT => 'm_glint', FigurePart::MOUTH => 'm_mouth', FigurePart::HAT => 'm_hat',
        ];
        $dressed = (new HumanoidLayout(self::clothed()))->parts($materials);
        $bare = (new HumanoidLayout(self::nude()))->parts($materials);

        self::assertSame(
            array_map(static fn (FigurePart $p): string => $p->name, $dressed),
            array_map(static fn (FigurePart $p): string => $p->name, $bare),
        );
        foreach ($bare as $i => $p) {
            self::assertNotContains($p->materialId, ['m_chest', 'm_shirt', 'm_pants', 'm_shoe'], $p->name);
            self::assertTrue($p->position->x === $dressed[$i]->position->x && $p->position->y === $dressed[$i]->position->y, $p->name);
            // What was not a garment keeps its role.
            if (!in_array($dressed[$i]->role, [FigurePart::CHEST, FigurePart::SHIRT, FigurePart::PANTS, FigurePart::SHOE], true)) {
                self::assertSame($dressed[$i]->materialId, $p->materialId, $p->name);
            }
        }
        $torso = array_values(array_filter($bare, static fn (FigurePart $p): bool => $p->name === 'Torso'))[0];
        self::assertSame('m_skin', $torso->materialId);
        // With only a skin material the whole body stands there bare.
        $onlySkin = (new HumanoidLayout(self::nude()))->parts([FigurePart::SKIN => 'm_skin']);
        foreach (['Torso', 'Hip', 'Leg_0', 'Shin_1', 'Foot_0', 'Arm_1', 'Deltoid_0', 'Forearm_0', 'Hand_1'] as $name) {
            self::assertContains($name, array_map(static fn (FigurePart $p): string => $p->name, $onlySkin), $name);
        }
    }

    public function testTheNudeRingsLieInsideTheClothedOnes(): void
    {
        $dressed = new BodyProfiles();
        $bare = BodyProfiles::nude();
        $smaller = 0;
        foreach (['torso', 'pelvis', 'neck', 'upperArm', 'forearm', 'deltoid', 'thigh', 'calf'] as $table) {
            self::assertCount(count($dressed->$table), $bare->$table, $table);
            foreach ($dressed->$table as $i => $ring) {
                $last = count($ring) >= 7 ? 4 : 3;
                foreach ($ring as $j => $v) {
                    if ($j === 0 || $j > $last) {
                        self::assertSame($v, $bare->$table[$i][$j], "{$table}[{$i}][{$j}] (height and centres do not move)");
                    } else {
                        self::assertLessThanOrEqual($v, $bare->$table[$i][$j], "{$table}[{$i}][{$j}]");
                        $smaller += $bare->$table[$i][$j] < $v ? 1 : 0;
                    }
                }
            }
        }
        self::assertGreaterThan(100, $smaller);
        // The ankle runs thinner than the trouser hem it replaces.
        self::assertLessThan($dressed->calf[6][1] * 0.7, $bare->calf[6][1]);
    }

    public function testNudeProfilesKeepTheHandsAndCustomTables(): void
    {
        $custom = new BodyProfiles(handTriangles: 900, handThickness: 1.2);
        $bare = BodyProfiles::nude($custom);

        self::assertSame(900, $bare->handTriangles);
        self::assertSame(1.2, $bare->handThickness);
        self::assertSame($custom->handCuff, $bare->handCuff);
    }

    public function testTheBareFootKeepsTheShoesSocket(): void
    {
        $shoe = self::clothed()->generate('char_foot_r');
        $foot = self::nude()->generate('char_nude_foot_r');
        $left = self::nude()->generate('char_nude_foot_l');

        self::assertSame([], SocketContract::violations(self::clothed(), 'char_foot_r', $foot));
        self::assertLessThan($shoe->triangleCount(), $foot->triangleCount());
        [$min, $max] = self::extent($foot);
        // The sole plane is where the shoe's is, and the foot reaches no higher than the shoe.
        self::assertEqualsWithDelta(-0.044, $min[1], 1e-3);
        self::assertLessThan(self::extent($shoe)[1][1], $max[1]);
        // The left foot is the mirror of the right one.
        self::assertSame($foot->triangleCount(), $left->triangleCount());
        self::assertEqualsWithDelta(-$foot->vertices[0], $left->vertices[0], 1e-12);
    }

    public function testNakedPartsReachTheFullBodyHeight(): void
    {
        $nude = self::nude();
        $dressed = self::clothed();
        foreach (['torso', 'pelvis', 'thigh_r', 'calf_r', 'upperarm', 'deltoid_r'] as $part) {
            [$a, $b] = [self::extent($nude->generate($nude->meshId($part))), self::extent($dressed->generate($dressed->meshId($part)))];
            // Same joints: top and bottom stay within the end caps of the clothed part.
            self::assertEqualsWithDelta($b[0][1], $a[0][1], 0.03, "{$part} bottom");
            self::assertEqualsWithDelta($b[1][1], $a[1][1], 0.03, "{$part} top");
            // Inside the clothed silhouette.
            self::assertLessThanOrEqual($b[1][0] + 1e-9, $a[1][0], "{$part} x");
            self::assertLessThanOrEqual($b[1][2] + 1e-9, $a[1][2], "{$part} z");
        }
    }

    public function testDetailLevelsHaveTheirOwnIdsAndFewerTriangles(): void
    {
        $full = self::clothed();
        $low = new HumanoidKit((new HumanoidSpec())->withDetail(HumanoidDetail::low()));
        $medium = new HumanoidKit((new HumanoidSpec())->withDetail(HumanoidDetail::medium()));

        self::assertStringStartsWith('char_d50_200_0_', $low->meshId('torso') . '_');
        self::assertNotSame($low->meshId('torso'), $medium->meshId('torso'));
        $count = static fn (HumanoidKit $k, string $p): int => $k->generate($k->meshId($p))->triangleCount();
        foreach (['torso', 'pelvis', 'thigh_r', 'calf_r', 'upperarm', 'head', 'hair', 'foot_r'] as $part) {
            self::assertLessThan($count($full, $part), $count($medium, $part), "{$part} medium");
            self::assertLessThan($count($medium, $part), $count($low, $part), "{$part} low");
        }
        // The budget is the skin's; the nails come on top (about 400 triangles).
        self::assertLessThan(700, $count($low, 'hand_r'));
        self::assertLessThan(1200, $count($medium, 'hand_r'));
        self::assertTrue((new HumanoidDetail())->isFull());
        self::assertSame(16, (new HumanoidDetail())->segments(16));
        self::assertSame(8, HumanoidDetail::low()->segments(16));
        self::assertSame(6, HumanoidDetail::low()->segments(6), 'never below the minimum');
    }

    public function testNoFaceDropsTheFacePartsFromTheLayoutOnly(): void
    {
        $kit = new HumanoidKit((new HumanoidSpec())->withDetail(new HumanoidDetail(0.5, null, false)));
        $names = array_map(static fn (FigurePart $p): string => $p->name, (new HumanoidLayout($kit))->geometry());

        foreach (['Eyes', 'Pupils', 'Glints', 'Brows', 'Nose', 'Mouth'] as $face) {
            self::assertNotContains($face, $names);
        }
        foreach (['Torso', 'Head', 'Hair', 'Cap', 'Hand_1', 'Foot_0'] as $kept) {
            self::assertContains($kept, $names);
        }
    }

    public function testDetailIsValidated(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new HumanoidDetail(1.5);
    }

    /** @return array{0: array{0: float, 1: float, 2: float}, 1: array{0: float, 1: float, 2: float}} min, max */
    private static function extent(MeshData $mesh): array
    {
        $b = $mesh->bounds();

        return [[$b['min']->x, $b['min']->y, $b['min']->z], [$b['max']->x, $b['max']->y, $b['max']->z]];
    }
}
