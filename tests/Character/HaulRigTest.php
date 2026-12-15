<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Character;

use PHPolygon\Character\BodyDimensions;
use PHPolygon\Character\FigureStance;
use PHPolygon\Character\HaulRig;
use PHPolygon\Character\HumanoidKit;
use PHPolygon\Character\HumanoidLayout;
use PHPolygon\Character\HumanoidSpec;
use PHPolygon\Component\HumanoidHaul;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The arm IK of a hauling figure: hands on the grips, a connected arm, a stable elbow. */
final class HaulRigTest extends TestCase
{
    /** @return iterable<string, array{0: Vec3}> targets of the right arm (side -1), all within reach */
    public static function targets(): iterable
    {
        yield 'cart handle in front' => [new Vec3(-0.25, 0.95, 0.38)];
        yield 'barrow behind' => [new Vec3(-0.22, 0.85, -0.30)];
        yield 'box in front of the chest' => [new Vec3(-0.22, 1.00, 0.30)];
        yield 'hands close together' => [new Vec3(-0.02, 1.10, 0.35)];
        yield 'wide bar' => [new Vec3(-0.55, 1.10, 0.20)];
        yield 'overhead' => [new Vec3(-0.25, 1.85, 0.15)];
        yield 'hanging' => [new Vec3(-0.205, 0.71, 0.0)];
    }

    #[DataProvider('targets')]
    public function testTheHandReachesTheGripAndTheArmStaysConnected(Vec3 $target): void
    {
        $body = new BodyDimensions();
        $shoulder = new Vec3(-$body->armSpacing, $body->shoulderY, 0.0);
        $arm = HaulRig::armReach($body, $shoulder, $target, new Vec3(-0.25, -0.15, -1.0));

        self::assertLessThanOrEqual(1.0, $arm['reach']);
        self::assertLessThan(1e-6, $arm['hand']->sub($target)->length(), 'hand is off the grip (m)');
        // Forward kinematics of the two rotations, as the flat parts are drawn.
        $elbow = $shoulder->add($arm['upper']->rotateVec3(new Vec3(0.0, -$body->upperArmLength, 0.0)));
        self::assertLessThan(1e-6, $elbow->sub($arm['elbow'])->length());
        $hand = $elbow->add($arm['lower']->rotateVec3(new Vec3(0.0, -$body->forearmLength - $body->handDrop(), 0.0)));
        self::assertLessThan(1e-6, $hand->sub($target)->length());
        // One hinge: upper arm and forearm only differ by a turn about the elbow's local X.
        $x = new Vec3(1.0, 0.0, 0.0);
        self::assertLessThan(1e-6, $arm['upper']->rotateVec3($x)->sub($arm['lower']->rotateVec3($x))->length());
        // The elbow bends the natural way: the forearm turns toward the hinge's forward side (negative angle).
        $bend = $arm['upper']->conjugate()->multiply($arm['lower'])->rotateVec3(new Vec3(0.0, -1.0, 0.0));
        self::assertGreaterThan(-1e-9, $bend->z, 'elbow bends backwards');
    }

    public function testAnUnreachableGripStretchesTheArmTowardIt(): void
    {
        $body = new BodyDimensions();
        $shoulder = new Vec3(-$body->armSpacing, $body->shoulderY, 0.0);
        $target = $shoulder->add(new Vec3(0.0, 0.0, 2.0));
        $arm = HaulRig::armReach($body, $shoulder, $target, new Vec3(-0.25, -0.15, -1.0));

        self::assertGreaterThan(3.0, $arm['reach']);
        $length = $body->upperArmLength + $body->forearmLength + $body->handDrop();
        self::assertEqualsWithDelta($length, $arm['hand']->z, 1e-6);
        self::assertEqualsWithDelta($body->shoulderY, $arm['hand']->y, 1e-6);
        self::assertFalse(is_nan($arm['upper']->w));
    }

    public function testAStraightHangingArmHasTheRigsOwnTwist(): void
    {
        $body = new BodyDimensions();
        $shoulder = new Vec3(0.0, $body->shoulderY, 0.0);
        $length = $body->upperArmLength + $body->forearmLength + $body->handDrop();
        // Elbow hint straight back: the hinge is local X, as for every arm pose of the layout.
        $arm = HaulRig::armReach($body, $shoulder, $shoulder->add(new Vec3(0.0, -$length, 0.0)), new Vec3(0.0, 0.0, -1.0));

        self::assertEqualsWithDelta(1.0, abs($arm['upper']->dot(Quaternion::identity())), 1e-6);
        self::assertEqualsWithDelta(1.0, abs($arm['lower']->dot(Quaternion::identity())), 1e-6);
    }

    public function testDegenerateTargetsStayFinite(): void
    {
        $body = new BodyDimensions();
        $shoulder = new Vec3(0.0, 1.36, 0.0);
        $pole = new Vec3(0.0, 0.0, -1.0);
        foreach ([$shoulder, $shoulder->add($pole->mul(0.4)), $shoulder->sub($pole->mul(0.4))] as $target) {
            $arm = HaulRig::armReach($body, $shoulder, $target, $pole);
            foreach ([$arm['upper'], $arm['lower']] as $q) {
                self::assertEqualsWithDelta(1.0, $q->length(), 1e-9);
            }
            self::assertTrue(is_finite($arm['elbow']->x + $arm['elbow']->y + $arm['elbow']->z));
        }
    }

    public function testElbowDoesNotFlipWhileTheGripMoves(): void
    {
        $body = new BodyDimensions();
        $shoulder = new Vec3(-$body->armSpacing, $body->shoulderY, 0.0);
        $last = null;
        // From a barrow behind the hips over hanging to a handle in front.
        for ($i = 0; $i <= 200; $i++) {
            $target = new Vec3(-0.23, 0.90, -0.35 + 0.75 * $i / 200.0);
            $elbow = HaulRig::armReach($body, $shoulder, $target, new Vec3(-0.25, -0.15, -1.0))['elbow'];
            if ($last !== null) {
                self::assertLessThan(0.03, $elbow->sub($last)->length(), "elbow jumps at step {$i}");
            }
            $last = $elbow;
        }
    }

    public function testFactoriesPutTheRightHandAtMinusXAndCarryOnTheBoxSides(): void
    {
        $push = HumanoidHaul::push(0.5, 0.95, 0.4);
        self::assertEqualsWithDelta(-0.25, $push->rightGrip->x, 1e-9);
        self::assertEqualsWithDelta(0.25, $push->leftGrip->x, 1e-9);
        self::assertTrue($push->groundRelative);
        self::assertGreaterThan(0.0, $push->lean);

        self::assertLessThan(0.0, HumanoidHaul::pull(0.4, 0.9, 0.3)->rightGrip->z);

        $body = new BodyDimensions();
        $carry = HumanoidHaul::carry(new Vec3(0.4, 0.3, 0.3), new Vec3(0.0, 1.05, 0.32), $body);
        self::assertEqualsWithDelta(0.2 + $body->handWidth / 2.0, $carry->leftGrip->x, 1e-9);
        self::assertEqualsWithDelta(0.975, $carry->leftGrip->y, 1e-9);
        self::assertFalse($carry->groundRelative);
        $layout = new HumanoidLayout(new HumanoidKit(new HumanoidSpec(body: $body)));
        self::assertLessThanOrEqual(1.0, $layout->armReach(-1, $carry->rightGrip)['reach']);
        self::assertLessThanOrEqual(1.0, $layout->armReach(1, $carry->leftGrip)['reach']);
    }

    public function testStandingFigureHoldsWorldGripsAtAnyFacingAndKeepsItsLegs(): void
    {
        $layout = new HumanoidLayout(new HumanoidKit(new HumanoidSpec()));
        $stance = new FigureStance($layout);
        $anchor = new Vec3(4.0, 2.0, -3.0);
        $yaw = 0.8;
        $turn = FigureStance::bodyRotation($yaw);
        $right = $anchor->add($turn->rotateVec3(new Vec3(-0.25, 0.95, 0.38)));
        $left = $anchor->add($turn->rotateVec3(new Vec3(0.25, 0.95, 0.38)));
        $haul = new HumanoidHaul($right, $left, lean: 0.25, worldSpace: true);

        $plain = $stance->standingTransforms($anchor, $yaw, [], $yaw + 0.5);
        $held = $stance->standingTransforms($anchor, $yaw, [], $yaw + 0.5, $haul);

        self::assertSame(array_keys($plain), array_keys($held));
        self::assertSame(array_column($plain, 3), array_column($held, 3), 'same meshes: instancing is unaffected');
        self::assertLessThan(1e-6, $held['Hand_0'][0]->sub($right)->length());
        self::assertLessThan(1e-6, $held['Hand_1'][0]->sub($left)->length());
        foreach (['Hip', 'Leg_0', 'Leg_1', 'Shin_0', 'Shin_1', 'Foot_0', 'Foot_1'] as $name) {
            self::assertEquals($plain[$name], $held[$name], $name);
        }
        // The head leans forward with the body, on the body's facing, while it turns about itself.
        $forward = $turn->rotateVec3(new Vec3(0.0, 0.0, 1.0));
        $lead = $held['Head'][0]->sub($plain['Head'][0]);
        self::assertGreaterThan(0.1, $lead->dot($forward));
        self::assertEqualsWithDelta(0.0, $lead->cross($forward)->y, 1e-9);
        self::assertEqualsWithDelta(1.0, abs($held['Head'][1]->dot($plain['Head'][1])), 1e-9);
    }

    public function testWeightZeroIsThePlainPoseAndTheUpperRestIsTheLayouts(): void
    {
        $spec = new HumanoidSpec();
        $layout = new HumanoidLayout(new HumanoidKit($spec));
        $stance = new FigureStance($layout);
        $haul = HumanoidHaul::push(0.5, 0.95, 0.4);
        $haul->weight = 0.0;
        self::assertEquals(
            $stance->standingTransforms(new Vec3(0.0, 0.0, 0.0), 0.3),
            $stance->standingTransforms(new Vec3(0.0, 0.0, 0.0), 0.3, haul: $haul),
        );

        $rest = (new HaulRig($spec))->upperRest();
        self::assertEqualsCanonicalizing(HumanoidLayout::UPPER_BODY_PARTS, array_keys($rest));
        foreach ($layout->geometry() as $part) {
            if (isset($rest[$part->name])) {
                self::assertTrue($part->position->equals($rest[$part->name][0], 1e-12), $part->name);
            }
        }
    }
}
