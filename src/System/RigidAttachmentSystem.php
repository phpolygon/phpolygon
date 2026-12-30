<?php

declare(strict_types=1);

namespace PHPolygon\System;

use PHPolygon\Component\NameTag;
use PHPolygon\Component\RigidAttachment;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\AbstractSystem;
use PHPolygon\ECS\World;
use PHPolygon\Math\Vec3;

/**
 * Places every {@see RigidAttachment} on its anchor. Register it after whatever moves the
 * anchors ({@see RouteFollowerSystem}) and before Transform3DSystem and the physics.
 */
class RigidAttachmentSystem extends AbstractSystem
{
    /** How far a hidden entity is moved down (m). */
    public const float SUNK = 500.0;

    /** @var array<string, int> anchor name => entity id */
    private array $anchors = [];

    public function onWorldClear(World $world): void
    {
        $this->anchors = [];
    }

    public function update(World $world, float $dt): void
    {
        foreach ($world->query(RigidAttachment::class, Transform3D::class) as $entity) {
            $attachment = $entity->get(RigidAttachment::class);
            $anchor = $this->anchorOf($world, $attachment);
            if ($anchor === null) {
                continue;
            }
            $p = $anchor->position;
            $q = $anchor->rotation;
            $l = $attachment->localPosition;
            $r = $attachment->localRotation;
            $key = implode(',', [$p->x, $p->y, $p->z, $q->x, $q->y, $q->z, $q->w, $l->x, $l->y, $l->z, $r->x, $r->y, $r->z, $r->w, $attachment->hidden ? 1 : 0]);
            if ($key === $attachment->applied) {
                continue;
            }
            $attachment->applied = $key;

            $position = $p->add($q->rotateVec3($l));
            if ($attachment->hidden) {
                $position = $position->add(new Vec3(0.0, -self::SUNK, 0.0));
            }
            $transform = $entity->get(Transform3D::class);
            $transform->position = $position;
            $transform->rotation = $q->multiply($r);
            $transform->worldMatrix = $transform->getLocalMatrix();
        }
    }

    private function anchorOf(World $world, RigidAttachment $attachment): ?Transform3D
    {
        $id = $attachment->anchorId;
        if ($id !== null && $world->isAlive($id) && $world->tryGetComponent($id, NameTag::class)?->name === $attachment->anchor) {
            return $world->tryGetComponent($id, Transform3D::class);
        }
        $id = $this->anchors[$attachment->anchor] ?? null;
        if ($id === null || !$world->isAlive($id) || $world->tryGetComponent($id, NameTag::class)?->name !== $attachment->anchor) {
            $this->anchors = [];
            foreach ($world->query(NameTag::class, Transform3D::class) as $entity) {
                $this->anchors[$entity->get(NameTag::class)->name] ??= $entity->id;
            }
            $id = $this->anchors[$attachment->anchor] ?? null;
        }
        $attachment->anchorId = $id;

        return $id === null ? null : $world->tryGetComponent($id, Transform3D::class);
    }
}
