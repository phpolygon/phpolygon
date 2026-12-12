<?php

declare(strict_types=1);

namespace PHPolygon\Character;

use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;

/**
 * Procedural 2-bone walk of a figure with flat parts: the knee and elbow bend
 * is cumulative, left arm and right leg swing together. Poses are local to the
 * figure root, which travels toward its local +Z.
 *
 * Two leg modes. The default swings the legs as plain sticks (the foot turns with
 * the leg and slides on the ground). With `$plantedFeet` the legs follow
 * {@see PlantedGait}: the stance foot is planted (rolls heel, flat, ball, never
 * slides or turns), the swing foot travels forward and clears the floor. That
 * only holds when the phase is tied to the distance walked: advance it by
 * {@see strideRate()} radians per metre, not by an arbitrary rate. Arms are the
 * same in both modes.
 */
final class HumanoidGait
{
    /** Amplitude below which the planted legs fade into the rest pose. */
    private const float PLANTED_FADE = 0.25;

    private readonly ?PlantedGait $planted;

    public function __construct(private readonly HumanoidSpec $spec, bool $plantedFeet = false)
    {
        $this->planted = $plantedFeet ? new PlantedGait($spec->body) : null;
    }

    public function hasPlantedFeet(): bool
    {
        return $this->planted !== null;
    }

    /** Ground distance of one full stride cycle (two steps) in metres; null for the stick gait. */
    public function cycleDistance(): ?float
    {
        return $this->planted?->cycleDistance();
    }

    /**
     * Phase advance in radians per metre walked that keeps planted feet still (2 pi / cycle distance); null for the
     * stick gait. Short legs give a higher rate: they take shorter, faster steps.
     */
    public function strideRate(): ?float
    {
        return $this->planted?->strideRate();
    }

    /**
     * Vertical offset of the whole figure that goes with {@see pose()} (<= 0): the hip sinks a little in double support.
     * {@see \PHPolygon\System\HumanoidWalkSystem} gets it from its floor sampler; apply it to the root yourself when
     * nothing else puts the feet on the floor. Zero for the stick gait and at rest.
     */
    public function rootLift(float $phase, float $move): float
    {
        return $this->planted === null ? 0.0 : $this->plantedWeight($move) * $this->planted->rootLift($phase / (2.0 * M_PI));
    }

    /**
     * Position + rotation per limb part, keyed by part name. $phase is the stride
     * phase in radians, $move the amplitude 0..1; (0, 0) is the rest pose.
     *
     * @return array<string, array{0: Vec3, 1: Quaternion}>
     */
    public function pose(float $phase, float $move): array
    {
        $d = $this->spec->body;
        $stance = $this->spec->stance;
        $poses = [];
        // Planted legs: leg 1 strikes at phase 0, so the opposite arm is forward then.
        $armPhase = $this->planted === null ? $phase : $phase + M_PI / 2.0;
        foreach ([0, 1] as $i) {
            $side = $i === 0 ? -1 : 1;

            // Leg: i 0 sign -1, i 1 sign +1.
            if ($this->planted !== null) {
                $this->plantedLeg($poses, $i, $phase, $move);
            } else {
                self::solveLimb(
                    $poses, $i,
                    new Vec3($side * $d->legSpacing, $d->hipHeight(), 0.0),
                    $d->thighLength, $d->calfLength,
                    true, $i === 0 ? -1 : 1, $phase, $move,
                    'Leg', 'Shin', 'Foot', new Vec3(0.0, -$d->footDrop(), $d->footForward),
                );
            }

            // Arm: the opposite sign of the leg on the same side.
            self::solveLimb(
                $poses, $i,
                new Vec3($side * $d->armSpacing, $d->shoulderY, 0.0),
                $d->upperArmLength, $d->forearmLength,
                false, $i === 0 ? 1 : -1, $armPhase, $move,
                'Arm', 'Forearm', 'Hand', new Vec3(0.0, -$d->handDrop(), 0.0),
                $stance->armBase($side), $stance->elbowRest,
            );
        }

        return $poses;
    }

    private function plantedWeight(float $move): float
    {
        $x = max(0.0, min(1.0, $move / self::PLANTED_FADE));

        return $x * $x * (3.0 - 2.0 * $x);
    }

    /**
     * Planted leg i: hip pivot fixed at the standing hip height, thigh and shin from the IK, the shoe from the pitch
     * curve. Below the fade amplitude the pose is blended with the rest pose (planting is lost there, but a figure that
     * starts to walk does not jump).
     *
     * @param array<string, array{0: Vec3, 1: Quaternion}> $poses
     */
    private function plantedLeg(array &$poses, int $i, float $phase, float $move): void
    {
        if ($this->planted === null) {
            return;
        }
        $d = $this->spec->body;
        $pivot = new Vec3(($i === 0 ? -1 : 1) * $d->legSpacing, $d->hipHeight(), 0.0);
        $weight = $this->plantedWeight($move);
        $leg = $this->planted->leg($phase / (2.0 * M_PI), $i);
        $xAxis = new Vec3(1.0, 0.0, 0.0);

        $upperQ = Quaternion::fromAxisAngle($xAxis, $leg['upper']);
        $lowerQ = Quaternion::fromAxisAngle($xAxis, $leg['upper'] + $leg['knee']);
        $footQ = Quaternion::fromAxisAngle($xAxis, $leg['footPitch']);
        $ankle = new Vec3($pivot->x, $pivot->y + $leg['ankleY'], $leg['ankleZ']);
        $knee = $pivot->add($upperQ->rotateVec3(new Vec3(0.0, -$d->thighLength, 0.0)));
        $footPos = $ankle->add($footQ->rotateVec3(new Vec3(0.0, -$d->footDrop(), $d->footForward)));

        $solved = [
            "Leg_{$i}" => [$pivot, $upperQ],
            "Shin_{$i}" => [$knee, $lowerQ],
            "Foot_{$i}" => [$footPos, $footQ],
        ];
        if ($weight < 1.0) {
            $rest = [];
            self::solveLimb(
                $rest, $i, $pivot, $d->thighLength, $d->calfLength,
                true, $i === 0 ? -1 : 1, 0.0, 0.0,
                'Leg', 'Shin', 'Foot', new Vec3(0.0, -$d->footDrop(), $d->footForward),
            );
            foreach ($solved as $name => [$pos, $rot]) {
                [$restPos, $restRot] = $rest[$name];
                $solved[$name] = [
                    $restPos->add($pos->sub($restPos)->mul($weight)),
                    $restRot->slerp($rot, $weight),
                ];
            }
        }
        foreach ($solved as $name => $pose) {
            $poses[$name] = $pose;
        }
    }

    /** @param array<string, array{0: Vec3, 1: Quaternion}> $poses */
    private static function solveLimb(
        array &$poses,
        int $i,
        Vec3 $pivot,
        float $upperLen,
        float $lowerLen,
        bool $isLeg,
        int $sign,
        float $phase,
        float $move,
        string $upperName,
        string $lowerName,
        string $endName,
        Vec3 $endRest,
        ?Quaternion $base = null,
        float $restFlex = 0.0,
    ): void {
        $limbPhase = $phase + ($sign < 0 ? M_PI : 0.0);

        $ampU = $isLeg ? 0.6 : 0.5;
        // Forward is local +Z, so a forward swing is a negative X-rotation.
        $thetaUpper = -sin($limbPhase) * $ampU * $move;

        $flexAmp = $isLeg ? 1.1 : 0.7;
        $flex = $flexAmp * $move * max(0.0, sin($limbPhase + ($isLeg ? -1.1 : -0.6)));
        // The rest bend (the relaxed elbow) adds to the stride's flex.
        $thetaKnee = $isLeg ? $flex + $restFlex : -($flex + $restFlex);

        $xAxis = new Vec3(1.0, 0.0, 0.0);
        // $base (the arm's abduction) tilts the whole swing plane outward.
        $base ??= Quaternion::identity();
        $upperQ = $base->multiply(Quaternion::fromAxisAngle($xAxis, $thetaUpper));
        $jointPos = $pivot->add($upperQ->rotateVec3(new Vec3(0.0, -$upperLen, 0.0)));
        $lowerQ = $base->multiply(Quaternion::fromAxisAngle($xAxis, $thetaUpper + $thetaKnee));
        $tipPos = $jointPos->add($lowerQ->rotateVec3(new Vec3(0.0, -$lowerLen, 0.0)));

        if ($isLeg) {
            $footAngle = max(-0.8, min(0.8, -($thetaUpper + $thetaKnee) * 0.6));
            $endQ = Quaternion::fromAxisAngle($xAxis, $footAngle);
        } else {
            $endQ = $lowerQ;
        }
        $endPos = $tipPos->add($endQ->rotateVec3($endRest));

        $poses["{$upperName}_{$i}"] = [$pivot, $upperQ];
        $poses["{$lowerName}_{$i}"] = [$jointPos, $lowerQ];
        $poses["{$endName}_{$i}"] = [$endPos, $endQ];
    }
}
