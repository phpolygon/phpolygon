<?php

declare(strict_types=1);

namespace PHPolygon\Character;

use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;

/**
 * Procedural 2-bone walk of a figure with flat parts: the knee and elbow bend
 * is cumulative, left arm and right leg swing together. Poses are local to the
 * figure root, which travels toward its local +Z.
 */
final class HumanoidGait
{
    public function __construct(private readonly HumanoidSpec $spec) {}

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
        foreach ([0, 1] as $i) {
            $side = $i === 0 ? -1 : 1;

            // Leg: i 0 sign -1, i 1 sign +1.
            self::solveLimb(
                $poses, $i,
                new Vec3($side * $d->legSpacing, $d->hipHeight(), 0.0),
                $d->thighLength, $d->calfLength,
                true, $i === 0 ? -1 : 1, $phase, $move,
                'Leg', 'Shin', 'Foot', new Vec3(0.0, -$d->footDrop(), $d->footForward),
            );

            // Arm: the opposite sign of the leg on the same side.
            self::solveLimb(
                $poses, $i,
                new Vec3($side * $d->armSpacing, $d->shoulderY, 0.0),
                $d->upperArmLength, $d->forearmLength,
                false, $i === 0 ? 1 : -1, $phase, $move,
                'Arm', 'Forearm', 'Hand', new Vec3(0.0, -$d->handDrop(), 0.0),
                $stance->armBase($side), $stance->elbowRest,
            );
        }

        return $poses;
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
