<?php

declare(strict_types=1);

namespace PHPolygon\Character;

use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;

/**
 * One part of a figure in the figure's local frame (sole plane y = 0, facing +Z).
 * The role says what the part is made of; the caller maps roles to material ids.
 */
final readonly class FigurePart
{
    public const string SHIRT = 'shirt';
    /** The torso: usually the shirt colour in a material of its own (e.g. breathing). */
    public const string CHEST = 'chest';
    public const string PANTS = 'pants';
    public const string SKIN = 'skin';
    public const string HAIR = 'hair';
    public const string SHOE = 'shoe';
    public const string EYE_WHITE = 'eye_white';
    public const string PUPIL = 'pupil';
    public const string GLINT = 'glint';
    public const string MOUTH = 'mouth';
    /**
     * Optional overrides of {@see SKIN} for the forearms (a sleeve) and the hands (a glove): a part named Forearm_* / Hand_* takes
     * the material of this role when the caller gives one, else its skin material. The part's own `role` stays
     * {@see SKIN}; see {@see HumanoidLayout::parts()}.
     */
    public const string FOREARM = 'forearm';
    public const string HAND = 'hand';
    /** Optional: a figure wears the cap only when this role has a material. */
    public const string HAT = 'hat';
    /** The ground decal under a figure (contact shadow). */
    public const string GROUND = 'shadow';

    public function __construct(
        public string $name,
        public Vec3 $position,
        public Quaternion $rotation,
        public Vec3 $scale,
        public string $meshId,
        public string $role,
        public bool $castShadows = true,
        /** Empty until {@see HumanoidLayout::parts()} resolved the role. */
        public string $materialId = '',
    ) {}

    public function withMaterial(string $materialId): self
    {
        return new self($this->name, $this->position, $this->rotation, $this->scale, $this->meshId, $this->role, $this->castShadows, $materialId);
    }
}
