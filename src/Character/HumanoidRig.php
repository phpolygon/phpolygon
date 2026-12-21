<?php

declare(strict_types=1);

namespace PHPolygon\Character;

use PHPolygon\Animation\Pose;
use PHPolygon\Animation\PoseRig;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;

/**
 * The skeleton of a kit figure: a {@see PoseRig} derived from the spec alone, the binding of every layout part to
 * its joint, and the helpers that carry gait and haul poses, anchors and bounds over to it. A merged figure skinned
 * with this rig ({@see HumanoidLayout::merged()} with `skinned: true`) is ONE entity that walks, aims and idles
 * through the engine's pose system.
 *
 * Joints (FK order; side `_r` is the figure's right = layout index 0 = -X, `_l` index 1 = +X):
 * `pelvis` (root) > `spine` > `chest` > `neck` > `head`; `chest` > `shoulder_*` > `elbow_*` > `wrist_*`;
 * `pelvis` > `hip_*` > `knee_*` > `ankle_*`. The list never depends on which parts a figure wears, so a naked body,
 * a dressed one and every detail level share names, rest pose and inverse bind: one palette fits them all.
 *
 * Pivots: the shoulder, elbow, wrist, hip, knee and ankle are the joints the flat-part layout and
 * {@see HumanoidGait} already turn the limb parts about; the neck pivots at the shoulder line, the head at
 * `BodyDimensions::$neckY` (what {@see \PHPolygon\System\FigureFacingSystem} turns it about), the spine halfway
 * between pelvis and torso centre. The hand is one mesh: finger joints exist only on `forSpec($spec, true)` (30 more after these 17).
 *
 * Rest rotations are the layout's: the shoulder carries the arm's abduction, the elbow the relaxed bend. A skinned
 * figure is baked at the rest pose of the spec (no `armPitch`), because the inverse bind comes from this rest pose.
 */
final class HumanoidRig
{
    public const string PELVIS = 'pelvis';
    public const string SPINE = 'spine';
    public const string CHEST = 'chest';
    public const string NECK = 'neck';
    public const string HEAD = 'head';

    /** Joints of the arms and the parts above the waist: the set an aim pose or a layered upper body overrides. */
    public const array UPPER_BODY = [
        'spine', 'chest', 'neck', 'head',
        'shoulder_r', 'elbow_r', 'wrist_r', 'shoulder_l', 'elbow_l', 'wrist_l',
    ];

    public const array LEGS = ['hip_r', 'knee_r', 'ankle_r', 'hip_l', 'knee_l', 'ankle_l'];

    /** The finger joints of a rig built with `fingers: true` ({@see HumanoidHands::jointNames()}). */
    public const array FINGERS = [
        'thumb_1_r', 'thumb_2_r', 'thumb_3_r', 'index_1_r', 'index_2_r', 'index_3_r', 'middle_1_r', 'middle_2_r', 'middle_3_r',
        'ring_1_r', 'ring_2_r', 'ring_3_r', 'little_1_r', 'little_2_r', 'little_3_r',
        'thumb_1_l', 'thumb_2_l', 'thumb_3_l', 'index_1_l', 'index_2_l', 'index_3_l', 'middle_1_l', 'middle_2_l', 'middle_3_l',
        'ring_1_l', 'ring_2_l', 'ring_3_l', 'little_1_l', 'little_2_l', 'little_3_l',
    ];

    /** The part whose frame defines a joint's rotation, by joint (sided joints: `%s` is the side index 0 / 1). */
    private const array DEFINING_PART = [
        'pelvis' => 'Hip', 'chest' => 'Torso', 'neck' => 'Neck', 'head' => 'Head',
        'shoulder_r' => 'Arm_0', 'elbow_r' => 'Forearm_0', 'wrist_r' => 'Hand_0',
        'shoulder_l' => 'Arm_1', 'elbow_l' => 'Forearm_1', 'wrist_l' => 'Hand_1',
        'hip_r' => 'Leg_0', 'knee_r' => 'Shin_0', 'ankle_r' => 'Foot_0',
        'hip_l' => 'Leg_1', 'knee_l' => 'Shin_1', 'ankle_l' => 'Foot_1',
    ];

    private const array SIDED_PART_JOINT = [
        'Leg' => 'hip', 'Shin' => 'knee', 'Foot' => 'ankle',
        'Arm' => 'shoulder', 'Forearm' => 'elbow', 'Hand' => 'wrist',
    ];

    private function __construct() {}

    /** Name of a sided joint: `side(‘elbow’, -1)` = `elbow_r`; the figure's right is -X. */
    public static function side(string $joint, int $side): string
    {
        return $joint . ($side < 0 ? '_r' : '_l');
    }

    /**
     * The rig of a spec: the same for every look of that body. Register it with {@see \PHPolygon\Animation\PoseLibrary}.
     *
     * With `$fingers` the 30 finger joints of {@see HumanoidHands} are appended AFTER the 17 body joints, so the body's
     * names, order and indices stay what they are; a figure skinned with them needs its own rig id (the 17-joint
     * rig has no joint for its palette to name).
     */
    public static function forSpec(HumanoidSpec $spec, bool $fingers = false): PoseRig
    {
        $d = $spec->body;
        $stance = $spec->stance;
        $spineY = $d->pelvisY + 0.5 * ($d->torsoY - $d->pelvisY);
        $rig = new PoseRig();
        $rig->joint(self::PELVIS, null, new Vec3(0.0, $d->pelvisY, 0.0));
        $rig->joint(self::SPINE, self::PELVIS, new Vec3(0.0, $spineY - $d->pelvisY, 0.0));
        $rig->joint(self::CHEST, self::SPINE, new Vec3(0.0, $d->torsoY - $spineY, 0.0));
        $rig->joint(self::NECK, self::CHEST, new Vec3(0.0, $d->shoulderY - $d->torsoY, 0.0));
        $rig->joint(self::HEAD, self::NECK, new Vec3(0.0, $d->neckY - $d->shoulderY, 0.0));
        foreach ([-1, 1] as $side) {
            $shoulder = self::side('shoulder', $side);
            $elbow = self::side('elbow', $side);
            $rig->jointDegrees($shoulder, self::CHEST, new Vec3($side * $d->armSpacing, $d->shoulderY - $d->torsoY, 0.0), [0.0, 0.0, rad2deg($side * $stance->armAbduction)]);
            $rig->jointDegrees($elbow, $shoulder, new Vec3(0.0, -$d->upperArmLength, 0.0), [-rad2deg($stance->elbowRest), 0.0, 0.0]);
            $rig->joint(self::side('wrist', $side), $elbow, new Vec3(0.0, -$d->forearmLength, 0.0));
        }
        foreach ([-1, 1] as $side) {
            $hip = self::side('hip', $side);
            $knee = self::side('knee', $side);
            $rig->joint($hip, self::PELVIS, new Vec3($side * $d->legSpacing, $d->hipHeight() - $d->pelvisY, 0.0));
            $rig->joint($knee, $hip, new Vec3(0.0, -$d->thighLength, 0.0));
            $rig->joint(self::side('ankle', $side), $knee, new Vec3(0.0, -$d->calfLength, 0.0));
        }
        if ($fingers) {
            foreach ([-1, 1] as $side) {
                foreach (HumanoidHands::geometry($spec, $side) as $digit => $g) {
                    foreach ($g['joints'] as $n => $at) {
                        // The first joint hangs off the wrist, the others off the joint before them (both in the wrist's frame).
                        $parent = $n === 0 ? self::side('wrist', $side) : HumanoidHands::jointName($digit, $n, $side);
                        $offset = $n === 0 ? $at : $at->sub($g['joints'][$n - 1]);
                        $rig->joint(HumanoidHands::jointName($digit, $n + 1, $side), $parent, $offset);
                    }
                }
            }
        }

        return $rig;
    }

    /** The joint a layout part is rigged to (its heaviest influence), or null for a part the rig does not know. */
    public static function jointOf(string $part): ?string
    {
        $influences = self::influences($part);
        if ($influences === null) {
            return null;
        }
        arsort($influences);

        return (string) array_key_first($influences);
    }

    /**
     * Joint weights of a layout part ({@see HumanoidLayout} names): rigid, every vertex of the part follows one
     * joint (the shoulder caps follow the chest, as the cap of the flat-part walker stays on the torso). The kit's limb
     * meshes overlap round ends at the joints, so a rigid bend at the elbow, knee, neck and waist looks as the
     * flat-part walker's does. A cap shared half and half between chest and upper arm was tried and rejected: a
     * linear blend of two rotations that far apart collapses it (mean radius about the shoulder -65 % at an arm
     * raised 0.6 rad or more, measured on the default kit).
     *
     * @return array<string, float>|null joint => weight (always one joint with weight 1), null for an unknown part
     */
    public static function influences(string $part): ?array
    {
        // A garment piece ("Torso:jacket") follows the layout part it sits on.
        $part = explode(':', $part, 2)[0];
        $fixed = match ($part) {
            'Hip' => self::PELVIS,
            'Torso' => self::CHEST,
            'Neck' => self::NECK,
            default => in_array($part, HumanoidLayout::HEAD_PARTS, true) ? self::HEAD : null,
        };
        if ($fixed !== null) {
            return [$fixed => 1.0];
        }
        if (preg_match('/^(Deltoid|Leg|Shin|Foot|Arm|Forearm|Hand)_([01])$/', $part, $m) !== 1) {
            return null;
        }
        if ($m[1] === 'Deltoid') {
            return [self::CHEST => 1.0];
        }
        $side = $m[2] === '0' ? -1 : 1;

        return [self::side(self::SIDED_PART_JOINT[$m[1]], $side) => 1.0];
    }

    /**
     * A pose of the rig from the part frames a flat-part figure is placed with ({@see HumanoidGait::pose()},
     * {@see HaulRig::pose()}): per joint the rotation `rest^-1 * parentWorld^-1 * partWorld`, and the translation that
     * brings a limb joint to the part's position where the forward chain does not reach it by itself (a planted
     * foot's explicit ankle). Joints without a part frame stay at rest relative to their parent.
     *
     * @param array<string, array{0: Vec3, 1: Quaternion}> $parts layout part name => root-space position, rotation
     * @param ?Vec3 $rootOffset moves the whole body on top of the part frames, which stay as given (a hip dip:
     *        {@see HumanoidGait::rootLift()} as the Y component)
     */
    public static function poseFromParts(HumanoidSpec $spec, PoseRig $rig, array $parts, ?Vec3 $rootOffset = null): Pose
    {
        $d = $spec->body;
        $rotations = [];
        $translations = [];
        /** @var array<string, array{0: Vec3, 1: Quaternion}> $world */
        $world = [];
        foreach ($rig->joints() as $joint) {
            $name = $joint['name'];
            $parent = $joint['parent'];
            [$parentPos, $parentRot] = $parent === null ? [$rootOffset ?? Vec3::zero(), Quaternion::identity()] : $world[$parent];
            $base = $parentRot->multiply($joint['rest']);
            $frame = isset(self::DEFINING_PART[$name]) ? ($parts[self::DEFINING_PART[$name]] ?? null) : null;
            $local = $frame === null ? Quaternion::identity() : $base->inverse()->multiply($frame[1]);
            if ($frame !== null) {
                $rotations[$name] = $local->normalize();
            }
            $rot = $parentRot->multiply($joint['rest'])->multiply($local)->normalize();
            $pos = $parentPos->add($parentRot->rotateVec3($joint['offset']));
            if ($frame !== null && $parent !== null) {
                $target = self::pivotOf($name, $frame, $d)?->add($rootOffset ?? Vec3::zero());
                if ($target !== null && $target->sub($pos)->length() > 1e-6) {
                    $translations[$name] = $parentRot->inverse()->rotateVec3($target->sub($pos));
                    $pos = $target;
                }
            }
            $world[$name] = [$pos, $rot];
        }

        return new Pose($rotations, $rootOffset, $translations);
    }

    /**
     * Where a limb joint's pivot is, from the frame of its defining part: arms, legs and shins have their origin at
     * the joint; the hand and the foot hang below it. Null for the joints that are not placed from a part.
     *
     * @param array{0: Vec3, 1: Quaternion} $frame
     */
    private static function pivotOf(string $joint, array $frame, BodyDimensions $d): ?Vec3
    {
        $kind = substr($joint, 0, (int) strrpos($joint, '_'));

        return match ($kind) {
            'shoulder', 'elbow', 'hip', 'knee' => $frame[0],
            'wrist' => $frame[0]->sub($frame[1]->rotateVec3(new Vec3(0.0, -$d->handDrop(), 0.0))),
            'ankle' => $frame[0]->sub($frame[1]->rotateVec3(new Vec3(0.0, -$d->footDrop(), $d->footForward))),
            default => null,
        };
    }

    /**
     * Root-space world matrix (translation and rotation) of a joint under a raw pose. Hang a weapon, a lamp or a hat
     * on a joint of a skinned figure each frame: `figure world * jointMatrix(...) * anchorOffset`.
     *
     * @param array{0: array<string, array{0: float, 1: float, 2: float, 3: float}>, 1: array{0: float, 1: float, 2: float}|null, 2?: array<string, array{0: float, 1: float, 2: float}>} $rawPose
     * @throws \InvalidArgumentException for a joint the rig does not have
     */
    public static function jointMatrix(PoseRig $rig, array $rawPose, string $joint): Mat4
    {
        $solved = $rig->solveRaw($rawPose)[$joint] ?? throw new \InvalidArgumentException("HumanoidRig: no joint '{$joint}'.");

        return Mat4::trs(new Vec3($solved[0], $solved[1], $solved[2]), new Quaternion($solved[3], $solved[4], $solved[5], $solved[6]), Vec3::one());
    }

    /**
     * A rest frame of the layout (a {@see MergedFigure::anchor()}, e.g. `Hand_0`) in the space of the joint it is
     * rigged to: `jointMatrix(pose) * result` is where that frame is under the pose. At rest it is the frame itself.
     *
     * @param array{0: Vec3, 1: Quaternion} $restFrame position, rotation in the figure's frame
     */
    public static function inJointSpace(PoseRig $rig, string $joint, array $restFrame): Mat4
    {
        $rest = self::jointMatrix($rig, [[], null], $joint);

        return $rest->inverse()->multiply(Mat4::trs($restFrame[0], $restFrame[1], Vec3::one()));
    }

    /**
     * Named anchors in a joint's space: where a held thing sits. `hand_grip_r` / `hand_grip_l` are the hand's centre
     * (the point {@see HumanoidLayout::armReach()} puts on a grip, the frame of the `Hand_i` part moved to its
     * centre), `head_top` the top of the skull (the default hair stands about 1.5 cm higher). Anything else: take
     * the rest frame of a layout part ({@see MergedFigure::jointAnchor()}).
     *
     * @return array{joint: string, offset: Vec3}
     * @throws \InvalidArgumentException for an unknown name
     */
    public static function anchor(HumanoidSpec $spec, string $name): array
    {
        $d = $spec->body;
        $head = $spec->head;

        return match ($name) {
            'hand_grip_r' => ['joint' => 'wrist_r', 'offset' => new Vec3(0.0, -$d->handDrop(), 0.0)],
            'hand_grip_l' => ['joint' => 'wrist_l', 'offset' => new Vec3(0.0, -$d->handDrop(), 0.0)],
            'head_top' => ['joint' => self::HEAD, 'offset' => new Vec3(0.0, $d->shoulderY + $head->centerAboveShoulder - $d->neckY + $head->height / 2.0, 0.0)],
            default => throw new \InvalidArgumentException("HumanoidRig: no anchor '{$name}'."),
        };
    }

    /**
     * {@see anchor()} under a pose, as a root-space matrix.
     *
     * @param array{0: array<string, array{0: float, 1: float, 2: float, 3: float}>, 1: array{0: float, 1: float, 2: float}|null, 2?: array<string, array{0: float, 1: float, 2: float}>} $rawPose
     */
    public static function anchorMatrix(HumanoidSpec $spec, PoseRig $rig, array $rawPose, string $name): Mat4
    {
        $a = self::anchor($spec, $name);

        return self::jointMatrix($rig, $rawPose, $a['joint'])->multiply(Mat4::translation($a['offset']->x, $a['offset']->y, $a['offset']->z));
    }

    /**
     * Bounds that hold for every pose of the rig, from the dimensions alone: a box centred on the figure's axis
     * wide enough for a fully stretched arm or leg, as high as the head or a raised hand. Register a skinned figure
     * with it ({@see \PHPolygon\Geometry\SkinnedMeshRegistry::register()}), or the bind-pose bounds cull a figure
     * mid-stride at the edge of the view.
     *
     * @return array{min: array{0: float, 1: float, 2: float}, max: array{0: float, 1: float, 2: float}}
     */
    public static function bounds(HumanoidSpec $spec): array
    {
        $d = $spec->body;
        $arm = $d->upperArmLength + $d->forearmLength + 2.0 * $d->handDrop();
        $leg = $d->thighLength + $d->calfLength + $d->footDepth / 2.0;
        $reach = max($d->armSpacing + $arm, $d->legSpacing + $leg);
        $headTop = $d->shoulderY + $spec->head->centerAboveShoulder + $spec->head->height / 2.0;
        $top = max($headTop, $d->shoulderY + $arm);

        return ['min' => [-$reach, -0.1, -$reach], 'max' => [$reach, $top + 0.1, $reach]];
    }

    /**
     * Two raw poses layered: the rotations and translations of $joints from $over, everything else from $base. An
     * aim pose over a walk keeps the legs of the walk. The root offset is the base's.
     *
     * @param array{0: array<string, array{0: float, 1: float, 2: float, 3: float}>, 1: array{0: float, 1: float, 2: float}|null, 2?: array<string, array{0: float, 1: float, 2: float}>} $base
     * @param array{0: array<string, array{0: float, 1: float, 2: float, 3: float}>, 1: array{0: float, 1: float, 2: float}|null, 2?: array<string, array{0: float, 1: float, 2: float}>} $over
     * @param ?list<string> $joints null = {@see UPPER_BODY} and the {@see FINGERS} (an over-pose without fingers
     *        carries none, so the base's fingers are dropped to rest like any other joint of the set)
     * @return array{0: array<string, array{0: float, 1: float, 2: float, 3: float}>, 1: array{0: float, 1: float, 2: float}|null, 2?: array<string, array{0: float, 1: float, 2: float}>}
     */
    public static function layer(array $base, array $over, ?array $joints = null): array
    {
        $joints ??= [...self::UPPER_BODY, ...self::FINGERS];
        $rotations = $base[0];
        $translations = $base[2] ?? [];
        foreach ($joints as $joint) {
            unset($rotations[$joint], $translations[$joint]);
            if (isset($over[0][$joint])) {
                $rotations[$joint] = $over[0][$joint];
            }
            if (isset($over[2][$joint])) {
                $translations[$joint] = $over[2][$joint];
            }
        }
        $out = [$rotations, $base[1]];
        if ($translations !== []) {
            $out[2] = $translations;
        }

        return $out;
    }

    /**
     * A joint's rotation relative to rest as Euler degrees ([x, y, z], the order of {@see Pose::degrees()}), so a
     * baked pose can be saved in a {@see \PHPolygon\Animation\PoseDocument}.
     *
     * @return array{0: float, 1: float, 2: float}
     */
    public static function degreesOf(Quaternion $q): array
    {
        $q = $q->normalize();
        $sp = max(-1.0, min(1.0, -2.0 * ($q->y * $q->z - $q->x * $q->w)));
        $pitch = asin($sp);
        if (abs($sp) > 0.999999) {
            // Gimbal lock: all of the Y and Z rotation is one angle, put it in the yaw.
            $yaw = atan2(-2.0 * ($q->x * $q->z - $q->y * $q->w), 1.0 - 2.0 * ($q->y * $q->y + $q->z * $q->z));
            $roll = 0.0;
        } else {
            $yaw = atan2(2.0 * ($q->x * $q->z + $q->y * $q->w), 1.0 - 2.0 * ($q->x * $q->x + $q->y * $q->y));
            $roll = atan2(2.0 * ($q->x * $q->y + $q->z * $q->w), 1.0 - 2.0 * ($q->x * $q->x + $q->z * $q->z));
        }

        return [rad2deg($pitch), rad2deg($yaw), rad2deg($roll)];
    }
}
