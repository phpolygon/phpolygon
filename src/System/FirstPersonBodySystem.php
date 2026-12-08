<?php

declare(strict_types=1);

namespace PHPolygon\System;

use PHPolygon\Character\BodyDriverInterface;
use PHPolygon\Component\CharacterController3D;
use PHPolygon\Component\CharacterState;
use PHPolygon\Component\FigureBodyPart;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\AbstractSystem;
use PHPolygon\ECS\World;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;

/**
 * Places every {@see FigureBodyPart} relative to the driven character each frame
 * and animates walking, jumping and the head following the view pitch. Limbs
 * are solved as 2-bone forward kinematics.
 */
class FirstPersonBodySystem extends AbstractSystem
{
    private float $walkPhase = 0.0;
    private float $airTime = 0.0;
    private ?Vec3 $prevPos = null;

    /**
     * Show the parts marked hideInFirstPerson and drop the first-person
     * adjustments - for views from outside (previews, portraits, mirrors).
     */
    public bool $showHiddenParts = false;

    /** @param class-string<BodyDriverInterface> $driver component that provides yaw and pitch */
    public function __construct(private readonly string $driver) {}

    public function update(World $world, float $dt): void
    {
        $playerPos = null;
        $yaw = 0.0;
        $pitch = 0.0;
        $horizSpeed = 0.0;
        $grounded = true;

        foreach ($world->query(Transform3D::class, $this->driver, CharacterController3D::class) as $entity) {
            $t = $world->getComponent($entity->id, Transform3D::class);
            $driver = $world->getComponent($entity->id, $this->driver);
            $cc = $world->getComponent($entity->id, CharacterController3D::class);
            $playerPos = $t->position;
            $yaw = $driver->bodyYaw();
            $pitch = $driver->bodyPitch();
            $grounded = $cc->isGrounded;

            // Horizontal speed from the position delta: movement may be written
            // straight into the position. Not while coupled or animated - a ride
            // would read as sprinting.
            $isPhysicsControlled = $cc->state === CharacterState::Walking
                || $cc->state === CharacterState::Falling;
            if ($isPhysicsControlled && $this->prevPos !== null && $dt > 0.0001) {
                $dxz = sqrt(
                    ($playerPos->x - $this->prevPos->x) ** 2
                    + ($playerPos->z - $this->prevPos->z) ** 2,
                );
                $horizSpeed = $dxz / $dt;
            }
            $this->prevPos = $isPhysicsControlled
                ? new Vec3($playerPos->x, $playerPos->y, $playerPos->z)
                : null;
            break;
        }

        if ($playerPos === null) {
            return;
        }

        $speedFactor = min(1.0, $horizSpeed / 4.0);
        $isMoving = $horizSpeed > 0.3;

        // Ticks slowly at rest so the return from a paused stride is smooth.
        $this->walkPhase += $dt * ($isMoving && $grounded ? 3.0 + $speedFactor * 5.0 : 1.0);

        if (!$grounded) {
            $this->airTime += $dt;
        } else {
            $this->airTime = max(0.0, $this->airTime - $dt * 4.0);
        }
        $airFactor = min(1.0, $this->airTime * 3.0);

        $yawQ = Quaternion::fromEuler(0.0, $yaw, 0.0);
        $xAxis = new Vec3(1.0, 0.0, 0.0);

        // Clamped so the head does not snap past the torso.
        $headPitch = max(-1.0, min(1.0, $pitch * 0.6));

        // One pose per limb, solved once: the part query order is arbitrary.
        $pose = $this->solveLimbPoses($speedFactor, $airFactor);

        $tinyScale = new Vec3(0.0001, 0.0001, 0.0001);

        foreach ($world->query(Transform3D::class, FigureBodyPart::class) as $entity) {
            $t = $world->getComponent($entity->id, Transform3D::class);
            $body = $world->getComponent($entity->id, FigureBodyPart::class);

            if ($body->baseScale === null) {
                $body->baseScale = new Vec3($t->scale->x, $t->scale->y, $t->scale->z);
            }

            $hide = $body->hideInFirstPerson && !$this->showHiddenParts;
            $girth = $this->showHiddenParts ? 1.0 : $body->firstPersonGirth;
            $t->scale = match (true) {
                $hide => $tinyScale,
                $girth === 1.0 => $body->baseScale,
                default => new Vec3($body->baseScale->x * $girth, $body->baseScale->y, $body->baseScale->z * $girth),
            };

            // Through its own eyes the upper body leans back, clear of the near plane.
            $origin = $this->showHiddenParts
                ? $playerPos
                : $playerPos->add($yawQ->rotateVec3($body->firstPersonOffset));
            $eyesPitch = $this->showHiddenParts ? 0.0 : $body->firstPersonPitch;

            // --- 2-bone limb chain (arm / leg)
            if ($body->chainRole !== FigureBodyPart::CHAIN_NONE && isset($pose[$body->chainId])) {
                [$thetaUpper, $thetaKnee] = $pose[$body->chainId];
                $thetaUpper += $eyesPitch;
                $thetaKnee += $body->restBend;

                $pivotWorld = $origin->add($yawQ->rotateVec3($body->pivotOffset));
                // The abduction tilts the whole swing plane outward.
                $baseQ = $body->abduction !== 0.0
                    ? $yawQ->multiply(Quaternion::fromAxisAngle(new Vec3(0.0, 0.0, 1.0), $body->abduction))
                    : $yawQ;
                $upperQ = $baseQ->multiply(Quaternion::fromAxisAngle($xAxis, $thetaUpper));
                $jointWorld = $pivotWorld->add($upperQ->rotateVec3(new Vec3(0.0, -$body->upperLen, 0.0)));
                $lowerQ = $baseQ->multiply(Quaternion::fromAxisAngle($xAxis, $thetaUpper + $thetaKnee));

                // restYaw turns each segment about its own axis after the swing.
                $own = $body->restYaw !== 0.0
                    ? Quaternion::fromAxisAngle(new Vec3(0.0, 1.0, 0.0), $body->restYaw)
                    : null;
                if ($body->chainRole === FigureBodyPart::CHAIN_UPPER) {
                    $t->position = $pivotWorld;
                    $t->rotation = $own !== null ? $upperQ->multiply($own) : $upperQ;
                } elseif ($body->chainRole === FigureBodyPart::CHAIN_LOWER) {
                    $t->position = $jointWorld;
                    $t->rotation = $own !== null ? $lowerQ->multiply($own) : $lowerQ;
                } else { // CHAIN_END
                    $tipWorld = $jointWorld->add($lowerQ->rotateVec3(new Vec3(0.0, -$body->lowerLen, 0.0)));
                    // A foot levels out toward the ground; a hand follows the forearm.
                    if (str_contains($body->part, 'foot')) {
                        $footAngle = max(-0.8, min(0.8, -($thetaUpper + $thetaKnee) * 0.6));
                        $endQ = $yawQ->multiply(Quaternion::fromAxisAngle($xAxis, $footAngle));
                    } else {
                        $endQ = $lowerQ;
                    }
                    $t->position = $tipWorld->add($endQ->rotateVec3($body->restCenter));
                    $t->rotation = $own !== null ? $endQ->multiply($own) : $endQ;
                }
                continue;
            }

            // --- Simple part (torso, pelvis, neck, head, face)
            $bendAngle = ($body->followsPitch ? $headPitch : 0.0) + $eyesPitch;
            $bendQ = Quaternion::fromAxisAngle($xAxis, $bendAngle);

            $pivotWorld = $origin->add($yawQ->rotateVec3($body->pivotOffset));

            $bentCenterLocal = $bendQ->rotateVec3($body->restCenter);
            $bentCenterWorld = $yawQ->rotateVec3($bentCenterLocal);

            $t->position = $pivotWorld->add($bentCenterWorld);
            $t->rotation = $body->restYaw !== 0.0
                ? $yawQ->multiply($bendQ)->multiply(Quaternion::fromAxisAngle(new Vec3(0.0, 1.0, 0.0), $body->restYaw))
                : $yawQ->multiply($bendQ);
        }
    }

    /**
     * Upper swing and knee / elbow flex of all four limbs. Left arm and right leg
     * swing together; the knee folds backward, the elbow forward.
     *
     * @return array<string, array{0: float, 1: float}> chainId => [upper angle, relative joint angle]
     */
    private function solveLimbPoses(float $speedFactor, float $airFactor): array
    {
        // chainId => [is leg, swing sign]
        $limbs = [
            FigureBodyPart::PART_ARM_LEFT => [false, +1],
            FigureBodyPart::PART_ARM_RIGHT => [false, -1],
            FigureBodyPart::PART_LEG_LEFT => [true, -1],
            FigureBodyPart::PART_LEG_RIGHT => [true, +1],
        ];

        $move = $speedFactor * (1.0 - $airFactor);
        $out = [];
        foreach ($limbs as $chainId => [$isLeg, $sign]) {
            $phase = $this->walkPhase + ($sign < 0 ? M_PI : 0.0);

            $ampU = $isLeg ? 0.6 : 0.5;
            $thetaUpper = sin($phase) * $ampU * $move;
            // Air pose: legs tuck up (forward), arms lift slightly back.
            $thetaUpper += ($isLeg ? 0.55 : -0.35) * $airFactor;

            $flexAmp = $isLeg ? 1.1 : 0.7;
            $flex = $flexAmp * $move * max(0.0, sin($phase + ($isLeg ? -1.1 : -0.6)));
            $flex += ($isLeg ? 0.9 : 0.5) * $airFactor;
            $thetaKnee = $isLeg ? -$flex : $flex;

            $out[$chainId] = [$thetaUpper, $thetaKnee];
        }

        return $out;
    }
}
