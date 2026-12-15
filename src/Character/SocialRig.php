<?php

declare(strict_types=1);

namespace PHPolygon\Character;

use PHPolygon\Component\HumanoidHaul;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;

/**
 * Poses of a standing humanoid for talking and looking around, as pure functions: the head turned and nodded, and the
 * right hand raised in front of the chest and moving as the speaker's gesture ({@see \PHPolygon\System\HumanoidSocialRigSystem}
 * writes them). Everything is in the figure root's frame, like {@see HumanoidGait}; "right" is the figure's own right (part
 * index 0, kit -X). The legs and the other arm are not touched.
 */
final class SocialRig
{
    /** Hand gesture motion: how fast the hand moves, and how far (metres) it travels around its target. */
    private const float WAVE_HZ = 1.7;
    private const float WAVE_REACH = 0.05;

    private readonly HaulRig $rig;
    private readonly HumanoidGait $gait;

    public function __construct(private readonly HumanoidSpec $spec = new HumanoidSpec())
    {
        $this->rig = new HaulRig($spec);
        $this->gait = new HumanoidGait($spec);
    }

    /**
     * The head parts turned $yaw about the vertical axis (relative to the body, radians, positive toward the figure's left
     * as a heading) and $pitch about the side axis (positive = nodding down), about their shared origin.
     *
     * @return array<string, array{0: Vec3, 1: Quaternion}>
     */
    public function head(float $yaw, float $pitch): array
    {
        $rest = $this->rig->upperRest();
        $rotation = Quaternion::fromAxisAngle(new Vec3(0.0, 1.0, 0.0), $yaw)->multiply(Quaternion::fromAxisAngle(new Vec3(1.0, 0.0, 0.0), $pitch));
        $poses = [];
        foreach (HumanoidLayout::HEAD_PARTS as $name) {
            $poses[$name] = [$rest[$name][0], $rotation];
        }

        return $poses;
    }

    /**
     * The head parts at rest.
     *
     * @return array<string, array{0: Vec3, 1: Quaternion}>
     */
    public function headRest(): array
    {
        return $this->head(0.0, 0.0);
    }

    /**
     * The right arm raised by $amount (0 = hanging as the stand pose, 1 = the hand in front of the chest), the hand moving
     * with $time (seconds since the gesture began).
     *
     * @return array<string, array{0: Vec3, 1: Quaternion}> Arm_0, Forearm_0, Hand_0
     */
    public function hand(float $amount, float $time): array
    {
        $d = $this->spec->body;
        $stand = $this->gait->pose(0.0, 0.0);
        $amount = max(0.0, min(1.0, $amount));
        $shoulder = new Vec3(-$d->armSpacing, $d->shoulderY, 0.0);
        $length = $d->upperArmLength + $d->forearmLength + $d->handDrop();
        $w = 2.0 * M_PI * self::WAVE_HZ * $time;
        $target = new Vec3(
            -$d->armSpacing * 0.8 + self::WAVE_REACH * sin($w) * 0.6,
            $d->shoulderY - $length * 0.45 + self::WAVE_REACH * sin($w * 1.35 + 1.0),
            $length * 0.55 + self::WAVE_REACH * 0.5 * cos($w),
        );
        $pole = (new HumanoidHaul())->elbowPole;
        $reach = HaulRig::armReach($d, $shoulder, $target, new Vec3(-$pole->x, $pole->y, $pole->z));

        $upper = $stand['Arm_0'][1]->slerp($reach['upper'], $amount);
        $lower = $stand['Forearm_0'][1]->slerp($reach['lower'], $amount);
        $elbow = $shoulder->add($upper->rotateVec3(new Vec3(0.0, -$d->upperArmLength, 0.0)));
        $hand = $elbow->add($lower->rotateVec3(new Vec3(0.0, -$d->forearmLength - $d->handDrop(), 0.0)));

        return ['Arm_0' => [$shoulder, $upper], 'Forearm_0' => [$elbow, $lower], 'Hand_0' => [$hand, $lower]];
    }

    /**
     * The right arm at rest, exactly the stand pose.
     *
     * @return array<string, array{0: Vec3, 1: Quaternion}>
     */
    public function handRest(): array
    {
        $stand = $this->gait->pose(0.0, 0.0);

        return ['Arm_0' => $stand['Arm_0'], 'Forearm_0' => $stand['Forearm_0'], 'Hand_0' => $stand['Hand_0']];
    }
}
