<?php

declare(strict_types=1);

namespace PHPolygon\Character;

use PHPolygon\Animation\Pose;
use PHPolygon\Animation\PoseClip;
use PHPolygon\Animation\PoseDocument;
use PHPolygon\Animation\PoseRig;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;

/**
 * Base motion for the {@see HumanoidRig} skeleton, as engine-neutral data a game or an editor can load: an idle
 * (breathing), a walk baked from {@see HumanoidGait} (the stick gait or the planted one) and an aim pose with an
 * adjustable pitch. Every clip is keyframes in degrees, so {@see document()} saves as a `*.pose.json`
 * ({@see PoseDocument}).
 *
 * ```php
 * $spec = new HumanoidSpec();
 * HumanoidMotion::document($spec)->register();                       // rig 'humanoid', clips 'humanoid/idle', 'humanoid/walk', ...
 * $root->attach(new PosePlayer('humanoid', clip: 'humanoid/walk'));   // a skinned figure binds no parts
 * $renderer->setPalette(...);                                         // or: aim over the walk, see aimPose()
 * ```
 */
final class HumanoidMotion
{
    /** The aim pose never leans the head by more than this share of the aim pitch. */
    public const float AIM_HEAD_SHARE = 0.5;

    /** Largest aim pitch (radians) the pose takes; further is clamped. */
    public const float AIM_MAX_PITCH = 0.8;

    /** Radius (metres) of the cylinder the `hands_grip` clip of {@see document()} closes the hands around. */
    public const float GRIP_CLIP_RADIUS = 0.03;

    /** Most passes the wrist placement of a cylinder grip takes (it stops earlier once a pass moves the hand under 10 microns). */
    private const int GRIP_PASSES = 60;

    private function __construct() {}

    /**
     * One pose of the walk at a stride phase, the pose of {@see HumanoidGait::pose()} carried onto the rig (a planted
     * gait adds its hip dip as the pelvis offset; a joint translation appears only where the rig's forward chain misses a part, which the default spec never does).
     *
     * @param float $phase stride phase in radians (2 pi = one cycle, two steps)
     * @param float $move amplitude 0..1
     */
    public static function walkPose(HumanoidSpec $spec, PoseRig $rig, HumanoidGait $gait, float $phase, float $move = 1.0): Pose
    {
        $lift = $gait->rootLift($phase, $move);

        return HumanoidRig::poseFromParts($spec, $rig, $gait->pose($phase, $move), abs($lift) < 1e-12 ? null : new Vec3(0.0, $lift, 0.0));
    }

    /**
     * The walk cycle as a looping clip of `$keys` key poses (the first repeated as the last, linear between keys).
     * Play it at the speed that matches the figure's ground speed ({@see walkSpeed()}); with planted feet that is
     * what keeps them from sliding.
     *
     * @param float $duration seconds per cycle at speed 1
     * @param int $keys key poses per cycle: more is smoother and bigger
     */
    public static function walkClip(HumanoidSpec $spec, PoseRig $rig, bool $plantedFeet = false, float $move = 1.0, float $duration = 1.0, int $keys = 24): PoseClip
    {
        if ($keys < 4 || $duration <= 0.0) {
            throw new \InvalidArgumentException('HumanoidMotion::walkClip: at least 4 keys and a positive duration.');
        }
        $gait = new HumanoidGait($spec, $plantedFeet);
        $out = [];
        for ($k = 0; $k <= $keys; $k++) {
            $pose = $k === $keys ? $out[0][1] : self::authored(self::walkPose($spec, $rig, $gait, 2.0 * M_PI * $k / $keys, $move));
            $out[] = [$duration * $k / $keys, $pose];
        }

        return PoseClip::keyframes($out, true, false);
    }

    /**
     * The `PosePlayer::$speed` that makes a walk clip of `$clipDuration` seconds per cycle cover
     * `$metresPerSecond` on the ground: cycle distance / (metres per second) is the time of one cycle. Null for the
     * stick gait (it has no stride length, tune the speed by eye).
     */
    public static function walkSpeed(HumanoidSpec $spec, bool $plantedFeet, float $metresPerSecond, float $clipDuration = 1.0): ?float
    {
        $distance = (new HumanoidGait($spec, $plantedFeet))->cycleDistance();

        return $distance === null || $metresPerSecond <= 0.0 ? null : $metresPerSecond * $clipDuration / $distance;
    }

    /** A breathing idle: a slow loop of a degree or so in chest, head and shoulders. */
    public static function idleClip(float $duration = 4.0): PoseClip
    {
        $rest = Pose::degrees([]);
        $in = Pose::degrees([
            'spine' => [-0.5, 0.0, 0.0], 'chest' => [1.2, 0.0, 0.0], 'head' => [-0.7, 0.0, 0.0],
            'shoulder_r' => [0.0, 0.0, -0.8], 'shoulder_l' => [0.0, 0.0, 0.8],
        ]);

        return PoseClip::keyframes([[0.0, $rest], [$duration / 2.0, $in], [$duration, $rest]], true, true);
    }

    /**
     * Both hands on a weapon held in front of the chest, the whole thing pitched about the shoulder line: positive
     * pitch aims up, negative down (radians, clamped to {@see AIM_MAX_PITCH}). The arms come from the two-bone IK
     * ({@see HaulRig::armReach()}) so the hand centres land on the grips; the head follows by
     * {@see AIM_HEAD_SHARE} of the pitch. Only the arm and head joints are set: layer it over a walk or an idle with
     * {@see HumanoidRig::layer()}.
     *
     * Each distinct pitch is a distinct pose, so figures aiming at different angles do not share a palette; quantise
     * the pitch (a few degrees) when many figures aim at once.
     *
     * @param ?Vec3 $rightGrip hand-centre target of the figure's right hand (-X side), relative to the point between the
     *        shoulders, at pitch 0 (+Z forward); default a rifle's pistol grip
     * @param ?Vec3 $leftGrip the same for the supporting left hand; default a hand guard further forward
     * @param ?HandGrip $rightHand what the right hand does ({@see HandGrip}); null = relaxed, as it always was. For a
     *        {@see HandGrip::cylinder()} the grip above is the cylinder's axis, not the hand's centre, and the fingers
     *        close around it when the rig has finger joints
     * @param ?HandGrip $leftHand the same for the left hand
     */
    public static function aimPose(HumanoidSpec $spec, PoseRig $rig, float $pitch = 0.0, ?Vec3 $rightGrip = null, ?Vec3 $leftGrip = null, ?HandGrip $rightHand = null, ?HandGrip $leftHand = null): Pose
    {
        $pitch = max(-self::AIM_MAX_PITCH, min(self::AIM_MAX_PITCH, $pitch));
        $d = $spec->body;
        $pivot = new Vec3(0.0, $d->shoulderY, 0.0);
        $pitched = Quaternion::fromAxisAngle(new Vec3(1.0, 0.0, 0.0), -$pitch);
        $grips = [
            $rightGrip ?? new Vec3(-0.08, -0.06, 0.40),
            $leftGrip ?? new Vec3(0.04, -0.07, 0.55),
        ];
        $hands = [$rightHand, $leftHand];
        $parts = [];
        $fingers = [];
        foreach ([-1, 1] as $i => $side) {
            $target = $pivot->add($pitched->rotateVec3($grips[$i]));
            $shoulder = new Vec3($side * $d->armSpacing, $d->shoulderY, 0.0);
            $pole = new Vec3($side * 0.25, -0.15, -1.0);
            $hand = $hands[$i];
            $centre = $target;
            $turn = Quaternion::identity();
            $reach = HaulRig::armReach($d, $shoulder, $centre, $pole);
            if ($hand !== null && $hand->kind === HandGrip::CYLINDER) {
                // The cylinder's axis point goes on the target: turn the wrist so the hand's grip axis lies along the
                // cylinder, then put the wrist where that leaves the closed fingers on it. The forearm depends on
                // the target and the target on the forearm: a few passes settle it (a grip within reach: the arm
                // stretched to its end cannot also turn the hand, and the closed fingers then miss the cylinder).
                $c = HumanoidHands::gripCenter($spec, $side, $hand->radius);
                $axis = HumanoidHands::gripAxis($spec, $side);
                $sign = null;
                for ($pass = 0; $pass < self::GRIP_PASSES; $pass++) {
                    $forearm = $reach['lower'];
                    if ($hand->axis !== null) {
                        $want = $pitched->rotateVec3($hand->axis->normalize());
                        $have = $forearm->rotateVec3($axis);
                        // Which of the cylinder's two directions the hand takes is decided while the arm is still settling and
                        // then kept: with the hand near a right angle to it the choice would flip from pass to pass.
                        if ($pass < 6 || $sign === null) {
                            $sign = $have->dot($want) < 0.0 ? -1.0 : 1.0;
                        }
                        $turn = self::turnBetween($have, $want->mul($sign));
                    }
                    $wrist = $target->sub($turn->multiply($forearm)->rotateVec3($c));
                    // Half a step each pass: near the end of the arm's reach the forearm turns fast with the target, and a
                    // full step swings back and forth.
                    $proposed = $wrist->add($forearm->rotateVec3(new Vec3(0.0, -$d->handDrop(), 0.0)));
                    $step = $proposed->sub($centre);
                    $centre = $centre->add($step->mul(0.5));
                    $reach = HaulRig::armReach($d, $shoulder, $centre, $pole);
                    if ($step->length() < 1e-5) {
                        break;
                    }
                }
            }
            $forearm = $reach['lower'];
            $handFrame = $turn->multiply($forearm);
            $elbow = $shoulder->add($reach['upper']->rotateVec3(new Vec3(0.0, -$d->upperArmLength, 0.0)));
            $wristAt = $centre->add($forearm->rotateVec3(new Vec3(0.0, $d->handDrop(), 0.0)));
            $parts["Arm_{$i}"] = [$shoulder, $reach['upper']];
            $parts["Forearm_{$i}"] = [$elbow, $forearm];
            $parts["Hand_{$i}"] = [$hand !== null && $hand->kind === HandGrip::CYLINDER ? $wristAt->add($handFrame->rotateVec3(new Vec3(0.0, -$d->handDrop(), 0.0))) : $reach['hand'], $handFrame];
            if ($hand !== null && $rig->has(HumanoidHands::jointName('index', 1, $side))) {
                $fingers += $hand->fingers($spec, $side);
            }
        }
        $arms = HumanoidRig::poseFromParts($spec, $rig, $parts);
        $rotations = $arms->rotations + $fingers;
        $rotations[HumanoidRig::HEAD] = Quaternion::fromAxisAngle(new Vec3(1.0, 0.0, 0.0), -$pitch * self::AIM_HEAD_SHARE);

        return new Pose($rotations, null, $arms->translations);
    }

    /** The shortest rotation taking direction $a to direction $b (identity for the same direction). */
    private static function turnBetween(Vec3 $a, Vec3 $b): Quaternion
    {
        $a = $a->normalize();
        $b = $b->normalize();
        $axis = $a->cross($b);
        $sin = $axis->length();
        if ($sin < 1e-9) {
            return Quaternion::identity();
        }

        return Quaternion::fromAxisAngle($axis->mul(1.0 / $sin), atan2($sin, $a->dot($b)));
    }

    /**
     * The rig and the base clips as one document: `idle`, `walk` (the stick gait, 24 keys), `walk_planted` and
     * `aim` (pitch 0, one key). Register it ({@see PoseDocument::register()}) or save it (`toJson()`) for an editor.
     *
     * With `$fingers` the rig is the one with finger joints ({@see HumanoidRig::forSpec()}) and two clips more: `hands_open`
     * and `hands_grip` (both hands round a cylinder of {@see GRIP_CLIP_RADIUS}). Register it under an id of its own: a
     * figure skinned with fingers names joints the 17-joint rig does not have.
     */
    public static function document(HumanoidSpec $spec, string $id = 'humanoid', bool $fingers = false): PoseDocument
    {
        $rig = HumanoidRig::forSpec($spec, $fingers);
        $clips = [
            'idle' => self::idleClip(),
            'walk' => self::walkClip($spec, $rig),
            'walk_planted' => self::walkClip($spec, $rig, true),
            'aim' => PoseClip::keyframes([[0.0, self::authored(self::aimPose($spec, $rig, 0.0))]], false, false),
        ];
        if ($fingers) {
            $clips['hands_open'] = PoseClip::keyframes([[0.0, self::authored(new Pose(HumanoidHands::open($spec, -1) + HumanoidHands::open($spec, 1)))]], false, false);
            $clips['hands_grip'] = PoseClip::keyframes([[0.0, self::authored(new Pose(HumanoidHands::grip($spec, -1, self::GRIP_CLIP_RADIUS) + HumanoidHands::grip($spec, 1, self::GRIP_CLIP_RADIUS)))]], false, false);
        }

        return new PoseDocument($id, $rig, $clips);
    }

    /** The same pose with its rotations as authored degrees, which a {@see PoseDocument} can save. */
    private static function authored(Pose $pose): Pose
    {
        $degrees = [];
        foreach ($pose->rotations as $joint => $q) {
            $degrees[$joint] = HumanoidRig::degreesOf($q);
        }

        return Pose::degrees($degrees, $pose->rootOffset, $pose->translations);
    }
}
