<?php

declare(strict_types=1);

namespace PHPolygon\System;

use PHPolygon\Component\HaulLink;
use PHPolygon\Component\HumanoidHaul;
use PHPolygon\Component\NavMeshAgent;
use PHPolygon\Component\RouteFollower;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\AbstractSystem;
use PHPolygon\ECS\World;
use PHPolygon\Math\Angle;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;

/**
 * Keeps every figure with a {@see HaulLink} at its place on its carrier: position and facing from the carrier's
 * pose, hands on the carrier's handles (the figure's {@see HumanoidHaul} in world space, created when missing),
 * and the figure's {@see NavMeshAgent::$currentVelocity} set to the speed it moves at, which is what
 * {@see HumanoidWalkSystem} animates the stride from.
 *
 * Register it after {@see RouteFollowerSystem} (and after NavigationSystem, which would reset the velocity of
 * an idle agent) and before {@see HumanoidWalkSystem}.
 */
class HaulLinkSystem extends AbstractSystem
{
    public function update(World $world, float $dt): void
    {
        $ids = array_keys($world->componentPool(HaulLink::class));
        sort($ids);
        foreach ($ids as $id) {
            $link = $world->tryGetComponent($id, HaulLink::class);
            $root = $world->tryGetComponent($id, Transform3D::class);
            if (!$link instanceof HaulLink || !$root instanceof Transform3D) {
                continue;
            }
            $carrier = $world->isAlive($link->carrierId) ? $world->tryGetComponent($link->carrierId, Transform3D::class) : null;
            if (!$carrier instanceof Transform3D) {
                continue;
            }
            $this->follow($world, $id, $link, $root, $carrier, $dt);
        }
    }

    private function follow(World $world, int $id, HaulLink $link, Transform3D $root, Transform3D $carrier, float $dt): void
    {
        // A top-level carrier is read from its own fields: its matrix may still be last tick's.
        $matrix = $carrier->parentEntityId === null ? $carrier->getLocalMatrix() : $carrier->getWorldMatrix();

        // Rest: hands let go and the figure moves to its rest spot, both eased; carrying again undoes it.
        $resting = $link->isResting();
        $step = max(0.0, $link->easeRate) * $dt;
        $link->restAmount = max(0.0, min(1.0, $link->restAmount + ($resting ? $step : -$step)));
        $blend = $link->restAmount * $link->restAmount * (3.0 - 2.0 * $link->restAmount);
        $stand = $link->restStand !== null && $blend > 0.0
            ? new Vec3(
                $link->stand->x + ($link->restStand->x - $link->stand->x) * $blend,
                $link->stand->y + ($link->restStand->y - $link->stand->y) * $blend,
                $link->stand->z + ($link->restStand->z - $link->stand->z) * $blend,
            )
            : $link->stand;

        $position = $matrix->transformPoint($stand);
        $forward = $matrix->transformDirection(new Vec3(0.0, 0.0, 1.0));
        $flat = hypot($forward->x, $forward->z);
        $target = $link->yaw ?? 0.0;
        if ($resting) {
            $target = $this->restHeading($world, $link, $position, $target);
        } elseif ($flat > 1e-9) {
            $target = atan2($forward->x, $forward->z);
        }
        // Carrying keeps the carrier's heading exactly (it turns as the carrier does); only a rest facing and the way back are eased.
        if ($resting) {
            $link->returning = true;
        }
        if ($link->yaw === null || (!$link->returning && !$resting)) {
            $link->yaw = $target;
        } else {
            $link->yaw = Angle::turn($link->yaw, $target, $link->turnSpeed * $dt);
            if (!$resting && $link->restAmount <= 0.0 && abs(Angle::turn($link->yaw, $target, M_PI) - $link->yaw) < 1e-4) {
                $link->returning = false;
            }
        }
        $root->rotation = Quaternion::fromEuler(0.0, $link->yaw, 0.0);
        $root->position = $position;

        $agent = $world->tryGetComponent($id, NavMeshAgent::class);
        if ($agent instanceof NavMeshAgent) {
            $last = $link->lastPosition;
            $agent->currentVelocity = $last !== null && $dt > 0.0
                ? new Vec3(($position->x - $last->x) / $dt, 0.0, ($position->z - $last->z) / $dt)
                : Vec3::zero();
        }
        $link->lastPosition = $position;

        $this->grip($world, $id, $link, $matrix);

        if ($link->joinCrew && !$link->crewed) {
            $follower = $world->tryGetComponent($link->carrierId, RouteFollower::class);
            if ($follower instanceof RouteFollower) {
                $follower->addCrew($id);
                $link->crewed = true;
            }
        }
    }

    /** Heading the resting figure faces; $current stays when the point is where the figure stands or the entity is gone. */
    private function restHeading(World $world, HaulLink $link, Vec3 $from, float $current): float
    {
        $at = match ($link->restMode) {
            'point' => $link->restPoint,
            'entity' => $world->isAlive($link->restEntity)
                ? $world->tryGetComponent($link->restEntity, Transform3D::class)?->getWorldMatrix()->transformPoint(Vec3::zero())
                : null,
            default => null,
        };
        if ($link->restMode === 'yaw') {
            return $link->restYaw;
        }
        if ($at === null || hypot($at->x - $from->x, $at->z - $from->z) < 0.05) {
            return $current;
        }

        return atan2($at->x - $from->x, $at->z - $from->z);
    }

    private function grip(World $world, int $id, HaulLink $link, Mat4 $matrix): void
    {
        $haul = $world->tryGetComponent($id, HumanoidHaul::class);
        if (!$haul instanceof HumanoidHaul) {
            $haul = new HumanoidHaul(lean: $link->lean, worldSpace: true);
            $world->attachComponent($id, $haul);
        }
        $haul->worldSpace = true;
        $haul->groundRelative = false;
        $haul->weight = $link->weight * (1.0 - $link->restAmount);
        $haul->rightGrip = $matrix->transformPoint($link->rightHandle);
        $haul->leftGrip = $matrix->transformPoint($link->leftHandle);
    }
}
