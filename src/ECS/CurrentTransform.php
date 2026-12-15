<?php

declare(strict_types=1);

namespace PHPolygon\ECS;

use PHPolygon\Component\Transform3D;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;

/**
 * World pose of an entity as it is NOW: the parents' world matrices times the local one, built from the fields of
 * every Transform3D on the way up. {@see Transform3D::getWorldMatrix()} is what the last
 * {@see \PHPolygon\System\Transform3DSystem} pass left, one tick behind a system that moved the entity, or its parent,
 * earlier in this tick (route followers, walkers, anything running before Transform3DSystem). Use this where such a
 * mover and the reader share a tick: attaching a hand to a moving cart, aiming at a figure that has just moved.
 *
 * Costs one matrix build and one multiply per level of the hierarchy, so read it where the answer is needed (a few
 * entities per tick), not for every entity.
 */
final class CurrentTransform
{
    /** Identity for an entity without a Transform3D. */
    public static function worldMatrix(World $world, int $entityId): Mat4
    {
        $chain = [];
        $guard = 0;
        $id = $entityId;
        while ($id !== null && $guard++ < 64) {
            $transform = $world->isAlive($id) ? $world->tryGetComponent($id, Transform3D::class) : null;
            if (!$transform instanceof Transform3D) {
                break;
            }
            $chain[] = $transform;
            $id = $transform->parentEntityId;
        }

        $matrix = Mat4::identity();
        for ($i = count($chain) - 1; $i >= 0; $i--) {
            $matrix = $matrix->multiply($chain[$i]->getLocalMatrix());
        }

        return $matrix;
    }

    /** Where the entity's origin is in the world right now. */
    public static function position(World $world, int $entityId): Vec3
    {
        return self::worldMatrix($world, $entityId)->transformPoint(Vec3::zero());
    }

    /** $local, a point in the entity's frame, in the world right now. */
    public static function point(World $world, int $entityId, Vec3 $local): Vec3
    {
        return self::worldMatrix($world, $entityId)->transformPoint($local);
    }
}
