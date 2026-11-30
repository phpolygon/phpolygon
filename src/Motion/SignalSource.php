<?php

declare(strict_types=1);

namespace PHPolygon\Motion;

use PHPolygon\Component\Signals;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;

/**
 * Whose {@see Signals} a motion reads or writes: the named source, else the entity's own, else those of its
 * nearest ancestor. So a part declared below a machine's root needs no entity id. Resolved when asked; nothing
 * is written into the component.
 */
final class SignalSource
{
    /** The entity to ask for signals; $entityId itself when neither it nor an ancestor has any. */
    public static function of(World $world, int $entityId, ?int $source): int
    {
        if ($source !== null) {
            return $source;
        }
        $id = $entityId;
        while (!$world->hasComponent($id, Signals::class)) {
            $parent = $world->tryGetComponent($id, Transform3D::class)?->parentEntityId;
            if ($parent === null) {
                return $entityId;
            }
            $id = $parent;
        }

        return $id;
    }
}
