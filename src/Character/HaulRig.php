<?php

declare(strict_types=1);

namespace PHPolygon\Character;

use PHPolygon\Component\HumanoidHaul;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;

/**
 * Arms on grips: the two-bone IK that puts the hands of a flat-part figure onto a {@see HumanoidHaul}'s sockets, and
 * the upper body lean that goes with it. Pure; everything is in the figure root's frame (+Z forward). Only arm and
 * upper body parts are posed - hips and legs are the gait's, so planted feet stay planted.
 *
 * The lower segment of the arm is forearm plus {@see BodyDimensions::handDrop()}: the hand is rigid on the forearm
 * and its centre is what lands on the grip.
 */
final class HaulRig
{
    /**
     * Share of the upper arm's swing the shoulder cap follows (chosen by eye on preview renders): with a fixed cap an
     * arm reaching far back or forward leaves it standing out as a knob.
     */
    private const float CAP_FOLLOW = 0.5;

    public function __construct(private readonly HumanoidSpec $spec = new HumanoidSpec()) {}

    /**
     * One arm from the shoulder joint toward $target, the elbow bent toward $pole. Out of reach the arm is straight
     * and points at the target.
     *
     * @return array{upper: Quaternion, lower: Quaternion, elbow: Vec3, hand: Vec3, reach: float}
     *         upper arm and forearm rotation (the hand takes the forearm's), the joint and hand centre positions, and
     *         reach = target distance / arm length (> 1 = the hand does not get there)
     */
    public static function armReach(BodyDimensions $body, Vec3 $shoulder, Vec3 $target, Vec3 $pole): array
    {
        $l1 = $body->upperArmLength;
        $l2 = $body->forearmLength + $body->handDrop();
        $delta = $target->sub($shoulder);
        $distance = $delta->length();
        $dir = $distance < 1e-9 ? new Vec3(0.0, -1.0, 0.0) : $delta->div($distance);
        $d = max(abs($l1 - $l2) + 1e-6, min($l1 + $l2, $distance));

        // The bend direction: the pole without its part along the arm. A pole along the arm falls back to "back".
        $side = $pole->sub($dir->mul($pole->dot($dir)));
        foreach ([new Vec3(0.0, 0.0, -1.0), new Vec3(1.0, 0.0, 0.0)] as $fallback) {
            if ($side->length() >= 1e-6) {
                break;
            }
            $side = $fallback->sub($dir->mul($fallback->dot($dir)));
        }
        $side = $side->normalize();

        $along = ($l1 * $l1 - $l2 * $l2 + $d * $d) / (2.0 * $d);
        $across = sqrt(max(0.0, $l1 * $l1 - $along * $along));
        $elbow = $shoulder->add($dir->mul($along))->add($side->mul($across));
        $hand = $shoulder->add($dir->mul($d));

        // Elbow hinge = normal of the arm's plane, defined by the pole even for a straight arm.
        $hinge = $dir->cross($side)->normalize();

        return [
            'upper' => self::segmentRotation($hinge, $elbow->sub($shoulder)->normalize()),
            'lower' => self::segmentRotation($hinge, $hand->sub($elbow)->normalize()),
            'elbow' => $elbow,
            'hand' => $hand,
            'reach' => $distance / ($l1 + $l2),
        ];
    }

    /** A point of the upper body after leaning by $angle about the hip joints. */
    public function leanPoint(Vec3 $point, float $angle): Vec3
    {
        $pivot = new Vec3(0.0, $this->spec->body->hipHeight(), 0.0);

        return $pivot->add(Quaternion::fromAxisAngle(new Vec3(1.0, 0.0, 0.0), $angle)->rotateVec3($point->sub($pivot)));
    }

    /**
     * Lean any upper body part (also one the game added, e.g. something worn on the back) from its rest pose.
     *
     * @return array{0: Vec3, 1: Quaternion}
     */
    public function leanPose(Vec3 $position, Quaternion $rotation, float $angle): array
    {
        $turn = Quaternion::fromAxisAngle(new Vec3(1.0, 0.0, 0.0), $angle);

        return [$this->leanPoint($position, $angle), $turn->multiply($rotation)];
    }

    /**
     * The grips of $haul in the frame of a figure root at $origin with $rotation and $scale.
     *
     * @param float $bob how far the root is above the floor under it, for ground-relative grips
     * @return array{0: Vec3, 1: Vec3} right hand, left hand
     */
    public static function localGrips(HumanoidHaul $haul, Vec3 $origin, Quaternion $rotation, float $bob = 0.0, ?Vec3 $scale = null): array
    {
        $out = [];
        foreach ([$haul->rightGrip, $haul->leftGrip] as $grip) {
            if ($haul->worldSpace) {
                $local = $rotation->conjugate()->rotateVec3($grip->sub($origin));
                $out[] = $scale === null ? $local : new Vec3($local->x / $scale->x, $local->y / $scale->y, $local->z / $scale->z);
            } else {
                $out[] = $haul->groundRelative ? new Vec3($grip->x, $grip->y - $bob, $grip->z) : $grip;
            }
        }

        return [$out[0], $out[1]];
    }

    /**
     * Arms and upper body of a hauling figure.
     *
     * @param array{0: Vec3, 1: Vec3} $grips right and left hand, figure frame ({@see localGrips()})
     * @param array<string, array{0: Vec3, 1: Quaternion}> $base the figure's poses without the haul; Arm_i and
     *        Forearm_i are blended from, by {@see HumanoidHaul::$weight}
     * @return array<string, array{0: Vec3, 1: Quaternion}> arm parts and {@see HumanoidLayout::UPPER_BODY_PARTS}
     */
    public function pose(HumanoidHaul $haul, array $grips, array $base): array
    {
        $d = $this->spec->body;
        $weight = max(0.0, min(1.0, $haul->weight));
        $lean = $haul->lean * $weight;
        $poses = [];
        // Torso, neck and shoulder caps tilt; the head parts keep their rotation, so the figure looks ahead.
        foreach ($this->upperRest() as $name => [$position, $rotation]) {
            $poses[$name] = in_array($name, HumanoidLayout::HEAD_PARTS, true)
                ? [$this->leanPoint($position, $lean), $rotation]
                : $this->leanPose($position, $rotation, $lean);
        }

        foreach ([-1, 1] as $i => $side) {
            $shoulder = $this->leanPoint(new Vec3($side * $d->armSpacing, $d->shoulderY, 0.0), $lean);
            $pole = new Vec3($side * $haul->elbowPole->x, $haul->elbowPole->y, $haul->elbowPole->z);
            $reach = self::armReach($d, $shoulder, $grips[$i], $pole);
            $upper = $reach['upper'];
            $lower = $reach['lower'];
            if ($weight < 1.0 && isset($base["Arm_{$i}"], $base["Forearm_{$i}"])) {
                $upper = $base["Arm_{$i}"][1]->slerp($upper, $weight);
                $lower = $base["Forearm_{$i}"][1]->slerp($lower, $weight);
            }
            $elbow = $shoulder->add($upper->rotateVec3(new Vec3(0.0, -$d->upperArmLength, 0.0)));
            $hand = $elbow->add($lower->rotateVec3(new Vec3(0.0, -$d->forearmLength - $d->handDrop(), 0.0)));
            $poses["Deltoid_{$i}"] = [$shoulder, self::capRotation($lean, $upper, self::CAP_FOLLOW * $weight)];
            $poses["Arm_{$i}"] = [$shoulder, $upper];
            $poses["Forearm_{$i}"] = [$elbow, $lower];
            $poses["Hand_{$i}"] = [$hand, $lower];
        }

        return $poses;
    }

    /**
     * Rest pose of the upper body parts, the same as {@see HumanoidLayout::geometry()} places them.
     *
     * @return array<string, array{0: Vec3, 1: Quaternion}>
     */
    public function upperRest(): array
    {
        $d = $this->spec->body;
        $identity = Quaternion::identity();
        $head = new Vec3(0.0, $d->shoulderY + $this->spec->head->centerAboveShoulder, 0.0);
        $rest = [
            'Torso' => [new Vec3(0.0, $d->torsoY, 0.0), $identity],
            'Neck' => [new Vec3(0.0, $d->neckY, 0.0), $identity],
        ];
        foreach (HumanoidLayout::HEAD_PARTS as $name) {
            $rest[$name] = [$head, $identity];
        }
        foreach ([-1, 1] as $i => $side) {
            $rest["Deltoid_{$i}"] = [new Vec3($side * $d->armSpacing, $d->shoulderY, 0.0), $identity];
        }

        return $rest;
    }

    /** The shoulder cap: leaned with the body, then swung (without twist) a share of the way to the upper arm. */
    private static function capRotation(float $lean, Quaternion $upper, float $share): Quaternion
    {
        $leaned = Quaternion::fromAxisAngle(new Vec3(1.0, 0.0, 0.0), $lean);
        $down = new Vec3(0.0, -1.0, 0.0);
        $from = $leaned->rotateVec3($down);
        $to = $upper->rotateVec3($down);
        $axis = $from->cross($to);
        $sine = $axis->length();
        if ($sine < 1e-9) {
            return $leaned;
        }

        return Quaternion::fromAxisAngle($axis->div($sine), atan2($sine, $from->dot($to)) * $share)->multiply($leaned);
    }

    /** Rotation of a limb mesh (hangs along -Y, elbow hinge = local X) that points it along $dir. */
    private static function segmentRotation(Vec3 $hinge, Vec3 $dir): Quaternion
    {
        $y = $dir->mul(-1.0);
        $z = $hinge->cross($y)->normalize();

        return Quaternion::fromRotationMatrix(new Mat4([
            $hinge->x, $hinge->y, $hinge->z, 0.0,
            $y->x, $y->y, $y->z, 0.0,
            $z->x, $z->y, $z->z, 0.0,
            0.0, 0.0, 0.0, 1.0,
        ]))->normalize();
    }
}
