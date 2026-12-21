<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Character;

use PHPolygon\Character\HandGrip;
use PHPolygon\Character\HumanoidHands;
use PHPolygon\Character\HumanoidMotion;
use PHPolygon\Character\HumanoidRig;
use PHPolygon\Character\HumanoidSpec;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPUnit\Framework\TestCase;

/** Finger joints, the grip and open poses, and the aim pose that places a gripping hand on a cylinder. */
final class HumanoidHandsTest extends TestCase
{
    public function testTheFingerJointsComeAfterTheSeventeenAndTheDefaultRigIsUnchanged(): void
    {
        $spec = new HumanoidSpec();
        $plain = HumanoidRig::forSpec($spec)->jointNames();
        $fingered = HumanoidRig::forSpec($spec, true)->jointNames();

        $this->assertCount(17, $plain);
        $this->assertCount(47, $fingered);
        $this->assertSame($plain, array_slice($fingered, 0, 17));
        $this->assertSame(HumanoidRig::FINGERS, array_slice($fingered, 17));
        $this->assertSame(HumanoidRig::FINGERS, HumanoidHands::jointNames());
    }

    public function testGripCurlsEveryFingerAndTheLeftHandMirrorsTheRight(): void
    {
        $spec = new HumanoidSpec();
        $right = HumanoidHands::grip($spec, -1, 0.025);
        $left = HumanoidHands::grip($spec, 1, 0.025);

        $this->assertCount(15, $right);
        foreach ($right as $name => $q) {
            $this->assertEqualsWithDelta(1.0, $q->length(), 1e-9, $name);
        }
        foreach (HumanoidHands::DIGITS as $digit) {
            foreach ([1, 2, 3] as $n) {
                $r = $right[HumanoidHands::jointName($digit, $n, -1)];
                $l = $left[HumanoidHands::jointName($digit, $n, 1)];
                $this->assertEqualsWithDelta(abs($r->w), abs($l->w), 1e-9, "$digit $n curl");
            }
        }
    }

    public function testFingertipsEndUpOnTheCylinder(): void
    {
        $spec = new HumanoidSpec();
        $rig = HumanoidRig::forSpec($spec, true);
        foreach ([-1, 1] as $side) {
            $radius = 0.025;
            $raw = [[], null];
            foreach (HumanoidHands::grip($spec, $side, $radius) as $joint => $q) {
                $raw[0][$joint] = [$q->x, $q->y, $q->z, $q->w];
            }
            $solved = $rig->solveRaw($raw);
            $wrist = $solved[HumanoidRig::side('wrist', $side)];
            $wq = new Quaternion($wrist[3], $wrist[4], $wrist[5], $wrist[6]);
            $centre = (new Vec3($wrist[0], $wrist[1], $wrist[2]))->add($wq->rotateVec3(HumanoidHands::gripCenter($spec, $side, $radius)));
            $axis = $wq->rotateVec3(HumanoidHands::gripAxis($spec, $side));
            foreach (['index', 'middle', 'ring', 'little'] as $digit) {
                $j = $solved[HumanoidHands::jointName($digit, 2, $side)];
                $v = (new Vec3($j[0], $j[1], $j[2]))->sub($centre);
                $distance = $v->sub($axis->mul($v->dot($axis)))->length();
                $this->assertEqualsWithDelta($radius, $distance, 0.015, "$digit side $side");
            }
        }
    }

    public function testRelaxedAndOpenHands(): void
    {
        $spec = new HumanoidSpec();
        $this->assertSame([], HumanoidHands::relaxed());
        $this->assertSame([], HandGrip::relaxed()->fingers($spec, -1));
        $open = HumanoidHands::open($spec, 1);
        $this->assertCount(15, $open);
        $this->assertEquals($open, HandGrip::open()->fingers($spec, 1));
        $this->assertEquals(HumanoidHands::grip($spec, -1, 0.02), HandGrip::cylinder(0.02)->fingers($spec, -1));
    }

    public function testACylinderNeedsAPositiveRadius(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        HandGrip::cylinder(0.0);
    }

    public function testAimPoseWithoutHandsIsTheOldAimPose(): void
    {
        $spec = new HumanoidSpec();
        $rig = HumanoidRig::forSpec($spec);
        $grip = new Vec3(0.04, -0.07, 0.5);
        $old = HumanoidMotion::aimPose($spec, $rig, 0.1, new Vec3(-0.08, -0.06, 0.4), $grip);
        $same = HumanoidMotion::aimPose($spec, $rig, 0.1, new Vec3(-0.08, -0.06, 0.4), $grip, null, HandGrip::relaxed());

        $this->assertEquals($old->raw(), $same->raw());
    }

    public function testAimPoseClosesTheFingersOnTheCylinderAxisAndTurnsTheWrist(): void
    {
        $spec = new HumanoidSpec();
        $rig = HumanoidRig::forSpec($spec, true);
        $pitch = 0.15;
        $shoulder = new Vec3(0.0, $spec->body->shoulderY, 0.0);
        $pitched = Quaternion::fromAxisAngle(new Vec3(1.0, 0.0, 0.0), -$pitch);
        $grip = new Vec3(0.04, -0.07, 0.55);
        $pose = HumanoidMotion::aimPose($spec, $rig, $pitch, new Vec3(-0.08, -0.06, 0.4), $grip, null, HandGrip::cylinder(0.025, new Vec3(0.0, 0.0, 1.0)));
        $solved = $rig->solveRaw($pose->raw());

        $wrist = $solved['wrist_l'];
        $wq = new Quaternion($wrist[3], $wrist[4], $wrist[5], $wrist[6]);
        $axis = $wq->rotateVec3(HumanoidHands::gripAxis($spec, 1));
        $want = $pitched->rotateVec3(new Vec3(0.0, 0.0, 1.0));
        $this->assertGreaterThan(0.99, abs($axis->dot($want)), 'the hand lies along the cylinder');
        $centre = (new Vec3($wrist[0], $wrist[1], $wrist[2]))->add($wq->rotateVec3(HumanoidHands::gripCenter($spec, 1, 0.025)));
        $this->assertLessThan(0.02, $centre->sub($shoulder->add($pitched->rotateVec3($grip)))->length(), 'the cylinder axis is where the grip target is');
    }

    public function testAimPoseSettlesBothHandsOnTheirCylinders(): void
    {
        $spec = new HumanoidSpec();
        $rig = HumanoidRig::forSpec($spec, true);
        $pitch = 0.15;
        $shoulder = new Vec3(0.0, $spec->body->shoulderY, 0.0);
        $pitched = Quaternion::fromAxisAngle(new Vec3(1.0, 0.0, 0.0), -$pitch);
        $cases = [[-1, new Vec3(-0.08, -0.06, 0.4), 0.02, new Vec3(0.0, 1.0, 0.0)], [1, new Vec3(0.04, -0.07, 0.55), 0.025, new Vec3(0.0, 0.0, 1.0)]];
        $pose = HumanoidMotion::aimPose($spec, $rig, $pitch, $cases[0][1], $cases[1][1], HandGrip::cylinder($cases[0][2], $cases[0][3]), HandGrip::cylinder($cases[1][2], $cases[1][3]));
        $solved = $rig->solveRaw($pose->raw());
        foreach ($cases as [$side, $grip, $radius, $direction]) {
            $w = $solved[HumanoidRig::side('wrist', $side)];
            $wq = new Quaternion($w[3], $w[4], $w[5], $w[6]);
            $centre = (new Vec3($w[0], $w[1], $w[2]))->add($wq->rotateVec3(HumanoidHands::gripCenter($spec, $side, $radius)));
            $axis = $wq->rotateVec3(HumanoidHands::gripAxis($spec, $side));
            $this->assertLessThan(0.002, $centre->sub($shoulder->add($pitched->rotateVec3($grip)))->length(), "side {$side}: axis point");
            $this->assertGreaterThan(0.999, abs($axis->dot($pitched->rotateVec3($direction))), "side {$side}: axis direction");
        }
    }

    public function testTheFingeredDocumentSurvivesAJsonRoundTrip(): void
    {
        $spec = new HumanoidSpec();
        $document = HumanoidMotion::document($spec, 'humanoid', true);
        $back = \PHPolygon\Animation\PoseDocument::fromJson($document->toJson());

        $this->assertEquals($document->toArray(), $back->toArray());
        $this->assertCount(47, $back->rig->jointNames());
    }

    public function testAimPoseOnTheSeventeenJointRigLeavesTheFingersOut(): void
    {
        $spec = new HumanoidSpec();
        $rig = HumanoidRig::forSpec($spec);
        $pose = HumanoidMotion::aimPose($spec, $rig, 0.0, null, new Vec3(0.04, -0.07, 0.5), null, HandGrip::cylinder(0.025, new Vec3(0.0, 0.0, 1.0)));

        $this->assertNotNull($pose->rotation('wrist_l'));
        $this->assertCount(17, $rig->jointNames());
    }

    public function testTheFingeredDocumentCarriesHandClips(): void
    {
        $spec = new HumanoidSpec();
        $plain = HumanoidMotion::document($spec);
        $fingered = HumanoidMotion::document($spec, 'humanoid', true);

        $this->assertNotSame($plain->toArray(), $fingered->toArray());
        $this->assertStringContainsString('hands_grip', json_encode($fingered->toArray(), JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('hands_grip', json_encode($plain->toArray(), JSON_THROW_ON_ERROR));
    }
}
