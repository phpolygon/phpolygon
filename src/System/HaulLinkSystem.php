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

        $position = $matrix->transformPoint($link->stand);
        $forward = $matrix->transformDirection(new Vec3(0.0, 0.0, 1.0));
        $flat = hypot($forward->x, $forward->z);
        if ($flat > 1e-9) {
            $root->rotation = Quaternion::fromEuler(0.0, atan2($forward->x, $forward->z), 0.0);
        }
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

    private function grip(World $world, int $id, HaulLink $link, Mat4 $matrix): void
    {
        $haul = $world->tryGetComponent($id, HumanoidHaul::class);
        if (!$haul instanceof HumanoidHaul) {
            $haul = new HumanoidHaul(lean: $link->lean, worldSpace: true);
            $world->attachComponent($id, $haul);
        }
        $haul->worldSpace = true;
        $haul->groundRelative = false;
        $haul->weight = $link->weight;
        $haul->rightGrip = $matrix->transformPoint($link->rightHandle);
        $haul->leftGrip = $matrix->transformPoint($link->leftHandle);
    }
}
