<?php

declare(strict_types=1);

namespace PHPolygon\Staging;

use PHPolygon\Component\BoxCollider3D;
use PHPolygon\Component\MeshCollider3D;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\StagedPart;
use PHPolygon\Component\Transform3D;

/**
 * Cached component references of one staged part, so the system searches the world only when it
 * changed.
 *
 * @internal to {@see \PHPolygon\System\StagedSceneSystem}
 */
final class StagedPartRef
{
    public function __construct(
        public readonly int $entityId,
        public readonly StagedPart $part,
        public readonly ?MeshRenderer $mesh,
        public readonly ?BoxCollider3D $box,
        public readonly ?MeshCollider3D $meshCollider,
        public readonly ?Transform3D $transform,
        /** Parts of one group switch in the same tick or not at all. */
        public readonly string $group,
    ) {
    }

    /** Whether writing $shown would change anything. */
    public function differs(bool $shown): bool
    {
        if ($this->mesh !== null && $this->mesh->visible !== $shown) {
            return true;
        }
        if (!$this->part->switchCollider) {
            return false;
        }

        return ($this->box !== null && $this->box->isTrigger === $shown)
            || ($this->meshCollider !== null && $this->meshCollider->isTrigger === $shown);
    }

    /** A trigger is passable for the physics and stays in its collider index, so switching is free. */
    public function apply(bool $shown): void
    {
        if ($this->mesh !== null && $this->mesh->visible !== $shown) {
            $this->mesh->visible = $shown;
        }
        if (!$this->part->switchCollider) {
            return;
        }
        if ($this->box !== null) {
            $this->box->isTrigger = !$shown;
        }
        if ($this->meshCollider !== null) {
            $this->meshCollider->isTrigger = !$shown;
        }
    }

    public function hasSwitchedCollider(): bool
    {
        return $this->part->switchCollider && ($this->box !== null || $this->meshCollider !== null);
    }
}
