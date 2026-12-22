<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Character;

use PHPolygon\Character\FigurePart;
use PHPolygon\Character\FigureStance;
use PHPolygon\Character\HumanoidKit;
use PHPolygon\Character\HumanoidLayout;
use PHPolygon\Geometry\MeshData;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPUnit\Framework\TestCase;

final class HumanoidLayoutTest extends TestCase
{
    private const array ORDER = [
        'Shadow', 'Torso', 'Hip', 'Neck', 'Head', 'Hair', 'Eyes', 'Pupils', 'Glints', 'Brows', 'Nose', 'Mouth', 'Cap',
        'Deltoid_0', 'Leg_0', 'Shin_0', 'Foot_0', 'Arm_0', 'Forearm_0', 'Hand_0',
        'Deltoid_1', 'Leg_1', 'Shin_1', 'Foot_1', 'Arm_1', 'Forearm_1', 'Hand_1',
    ];

    public static function setUpBeforeClass(): void
    {
        MeshRegistry::clear();
        // Stand-ins keep the layout tests quick: the layout only needs the ids.
        $triangle = new MeshData([0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 1.0, 0.0], [0.0, 0.0, 1.0, 0.0, 0.0, 1.0, 0.0, 0.0, 1.0], [0.0, 0.0, 1.0, 0.0, 0.0, 1.0], [0, 1, 2]);
        foreach ((new HumanoidKit())->ids() as $id) {
            MeshRegistry::register($id, $triangle);
        }
    }

    public static function tearDownAfterClass(): void
    {
        MeshRegistry::clear();
    }

    private static function layout(): HumanoidLayout
    {
        $shadow = new FigurePart('Shadow', new Vec3(0.0, 0.01, 0.0), Quaternion::identity(), new Vec3(0.4, 1.0, 0.4), 'disc', FigurePart::GROUND);

        return new HumanoidLayout(new HumanoidKit(), $shadow);
    }

    public function testPartOrderNamesAndShadowFlags(): void
    {
        $parts = self::layout()->geometry();

        self::assertSame(self::ORDER, array_map(static fn (FigurePart $p): string => $p->name, $parts));
        foreach ($parts as $part) {
            self::assertSame(!in_array($part->name, ['Eyes', 'Pupils', 'Glints', 'Brows', 'Nose', 'Mouth'], true), $part->castShadows, $part->name);
        }
        self::assertSame('char_foot_r', $parts[16]->meshId);
        self::assertSame('char_foot_l', $parts[23]->meshId);
        self::assertLessThan(0.0, $parts[16]->position->x);
    }

    public function testMaterialsComeFromTheCallerAndMissingRolesAreLeftOut(): void
    {
        $materials = [];
        foreach ([FigurePart::CHEST, FigurePart::SHIRT, FigurePart::PANTS, FigurePart::SKIN, FigurePart::HAIR, FigurePart::SHOE, FigurePart::EYE_WHITE, FigurePart::PUPIL, FigurePart::GLINT, FigurePart::MOUTH] as $role) {
            $materials[$role] = "mat_{$role}";
        }
        $parts = self::layout()->parts($materials);
        $names = array_map(static fn (FigurePart $p): string => $p->name, $parts);

        self::assertSame(array_values(array_diff(self::ORDER, ['Shadow', 'Cap'])), $names);
        self::assertSame('mat_chest', $parts[0]->materialId);
    }

    /**
     * @param list<FigurePart> $parts
     * @return array<string, string> material id by part name
     */
    private static function byName(array $parts): array
    {
        $out = [];
        foreach ($parts as $p) {
            $out[$p->name] = $p->materialId;
        }

        return $out;
    }

    public function testForearmAndHandRolesOverrideTheSkinMaterialOnlyWhereGiven(): void
    {
        $materials = [];
        foreach ([FigurePart::CHEST, FigurePart::SHIRT, FigurePart::PANTS, FigurePart::SKIN, FigurePart::HAIR, FigurePart::SHOE, FigurePart::EYE_WHITE, FigurePart::PUPIL, FigurePart::GLINT, FigurePart::MOUTH] as $role) {
            $materials[$role] = "mat_{$role}";
        }
        // Without the two roles nothing changes: forearms and hands are skin.
        $plain = self::byName(self::layout()->parts($materials));
        self::assertSame('mat_skin', $plain['Forearm_0']);
        self::assertSame('mat_skin', $plain['Hand_1']);

        // A sleeve and a glove: only forearms and hands change, the head and neck stay skin.
        $dressed = self::byName(self::layout()->parts($materials + [FigurePart::FOREARM => 'mat_sleeve', FigurePart::HAND => 'mat_glove']));
        self::assertSame('mat_sleeve', $dressed['Forearm_0']);
        self::assertSame('mat_sleeve', $dressed['Forearm_1']);
        self::assertSame('mat_glove', $dressed['Hand_0']);
        self::assertSame('mat_glove', $dressed['Hand_1']);
        self::assertSame('mat_skin', $dressed['Head']);
        self::assertSame('mat_skin', $dressed['Neck']);

        // One of the two alone.
        $glovesOnly = self::byName(self::layout()->parts($materials + [FigurePart::HAND => 'mat_glove']));
        self::assertSame('mat_skin', $glovesOnly['Forearm_0']);
        self::assertSame('mat_glove', $glovesOnly['Hand_0']);
    }

    public function testAnUnrotatedFlatStanceIsTheLayoutItself(): void
    {
        $layout = self::layout();
        $stance = new FigureStance($layout);
        $transforms = $stance->standingTransforms(new Vec3(0.0, 0.0, 0.0), FigureStance::YAW_UNROTATED);

        self::assertSame(self::ORDER, array_keys($transforms));
        foreach ($layout->geometry() as $part) {
            self::assertTrue($transforms[$part->name][0]->equals($part->position, 1e-12), $part->name);
        }
    }

    public function testYawRoundTripsAndFacesTheConvention(): void
    {
        foreach ([0.0, 0.7, -2.1, 3.0] as $yaw) {
            $rotation = FigureStance::bodyRotation($yaw);
            self::assertEqualsWithDelta($yaw, FigureStance::yawOf($rotation), 1e-9);
            $front = $rotation->rotateVec3(new Vec3(0.0, 0.0, 1.0));
            self::assertEqualsWithDelta(-sin($yaw), $front->x, 1e-9);
            self::assertEqualsWithDelta(-cos($yaw), $front->z, 1e-9);
        }
    }

    public function testTheUphillLegFoldsWhileTheHeadMayLead(): void
    {
        $stance = new FigureStance(self::layout());
        // A step: ground 0.2 m higher on the +X side.
        $ground = static fn (float $x, float $z): float => $x > 0.0 ? 0.2 : 0.0;
        $pos = new Vec3(0.0, 0.0, 0.0);
        $soles = $stance->soleHeights($ground, $pos, FigureStance::YAW_UNROTATED);
        self::assertSame([0 => 0.0, 1 => 0.2], $soles);

        $t = $stance->standingTransforms($pos, FigureStance::YAW_UNROTATED, $soles, 2.0);
        self::assertEqualsWithDelta(0.2, $t['Foot_1'][0]->y - $t['Foot_0'][0]->y, 1e-9);
        self::assertEqualsWithDelta(1.0, abs($t['Head'][1]->dot(FigureStance::bodyRotation(2.0))), 1e-9);
        self::assertEqualsWithDelta(1.0, abs($t['Torso'][1]->dot(Quaternion::identity())), 1e-9);

        $table = $stance->soleTable($ground, $pos);
        self::assertCount(24, $table);
        self::assertSame($table[0], FigureStance::solesAt($table, 0.0));
        self::assertSame([], FigureStance::solesAt([], 1.0));
    }
}
