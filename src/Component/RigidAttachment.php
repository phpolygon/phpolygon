<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\Hidden;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;

/**
 * A top-level entity that rides rigidly on another one, named by {@see $anchor}: parts of a
 * vehicle or vessel on the entity that drives it ({@see RouteFollower}). Unlike a parent
 * transform it keeps the entity top-level, so its box collider stays an oriented box with its
 * own rotation instead of the world AABB of a turned parent.
 *
 * {@see \PHPolygon\System\RigidAttachmentSystem} composes the pose from the anchor's and writes
 * it only when the anchor or this component changes, so another writer of the transform is
 * not fought while the group stands still. The anchor's scale does not apply.
 */
#[Serializable]
#[Category('Motion')]
class RigidAttachment extends AbstractComponent
{
    /** Name of the anchor entity ({@see NameTag}). */
    #[Property]
    public string $anchor = '';

    /** Place in the anchor's frame. */
    #[Property(editorHint: 'vec3')]
    public Vec3 $localPosition;

    #[Property]
    public Quaternion $localRotation;

    /** Out of the picture (cargo not loaded, a group that is away): the entity is sunk far below its place. */
    #[Property]
    public bool $hidden = false;

    #[Hidden]
    public ?int $anchorId = null;

    /** Pose inputs written last; null = not yet placed. */
    #[Hidden]
    public ?string $applied = null;

    public function __construct(
        string $anchor = '',
        ?Vec3 $localPosition = null,
        ?Quaternion $localRotation = null,
        bool $hidden = false,
    ) {
        $this->anchor = $anchor;
        $this->localPosition = $localPosition ?? new Vec3(0.0, 0.0, 0.0);
        $this->localRotation = $localRotation ?? Quaternion::identity();
        $this->hidden = $hidden;
    }

    /**
     * The attachment that keeps an entity at the place it has now relative to an anchor
     * standing at $anchorPosition with $anchorRotation.
     */
    public static function at(string $anchor, Vec3 $anchorPosition, Quaternion $anchorRotation, Vec3 $position, Quaternion $rotation): self
    {
        $inverse = $anchorRotation->conjugate();

        return new self($anchor, $inverse->rotateVec3($position->sub($anchorPosition)), $inverse->multiply($rotation));
    }
}
