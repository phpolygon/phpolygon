<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;
use PHPolygon\Math\Vec3;

/**
 * One part of a body that follows a controlled character (typically the player
 * in first person). {@see \PHPolygon\System\FirstPersonBodySystem} places and
 * animates it every frame.
 *
 * All coordinates are in the character's local frame (Y up, origin at the
 * capsule centre, facing -Z). pivotOffset is where the limb attaches (shoulder,
 * hip, neck), restCenter the mesh centre relative to that pivot at rest. Swing
 * rotates about the pivot around local X.
 */
#[Serializable]
#[Category('Animation')]
class FigureBodyPart extends AbstractComponent
{
    public const PART_HEAD = 'head';
    public const PART_HAIR = 'hair';
    public const PART_NECK = 'neck';
    public const PART_TORSO = 'torso';
    public const PART_HIP = 'hip';
    // Limbs are 2-bone: the ids below are the UPPER segment (arm / thigh),
    // *_LOWER_* the forearm / calf, *_HAND / FOOT_* the end.
    public const PART_ARM_LEFT = 'arm_left';
    public const PART_ARM_RIGHT = 'arm_right';
    public const PART_ARM_LOWER_LEFT = 'arm_lower_left';
    public const PART_ARM_LOWER_RIGHT = 'arm_lower_right';
    public const PART_HAND_LEFT = 'hand_left';
    public const PART_HAND_RIGHT = 'hand_right';
    public const PART_LEG_LEFT = 'leg_left';
    public const PART_LEG_RIGHT = 'leg_right';
    public const PART_LEG_LOWER_LEFT = 'leg_lower_left';
    public const PART_LEG_LOWER_RIGHT = 'leg_lower_right';
    public const PART_FOOT_LEFT = 'foot_left';
    public const PART_FOOT_RIGHT = 'foot_right';

    // Role of a part within its 2-bone limb chain.
    public const CHAIN_NONE = '';
    public const CHAIN_UPPER = 'upper'; // pivots at shoulder / hip
    public const CHAIN_LOWER = 'lower'; // pivots at elbow / knee
    public const CHAIN_END = 'end';     // hand / foot at the limb tip

    #[Property]
    public string $playerEntityName = 'Player';

    /** One of the PART_* constants. */
    #[Property]
    public string $part = '';

    #[Property]
    public Vec3 $pivotOffset;

    #[Property]
    public Vec3 $restCenter;

    /** Swing amplitude in radians (0 = static). */
    #[Property]
    public float $swingAmp = 0.0;

    /** +1 / -1 so opposite limbs swing in anti-phase, 0 for static parts. */
    #[Property]
    public int $swingSign = 0;

    /** The part follows the view pitch (head nodding). */
    #[Property]
    public bool $followsPitch = false;

    /** Limb id ('arm_left', ...) shared by the three parts of a chain. */
    #[Property]
    public string $chainId = '';

    /** One of the CHAIN_* constants. */
    #[Property]
    public string $chainRole = self::CHAIN_NONE;

    #[Property]
    public float $upperLen = 0.0;

    #[Property]
    public float $lowerLen = 0.0;

    /**
     * Scaled away while the camera looks out of the character's eyes (head,
     * face): they would clip through the camera.
     */
    #[Property]
    public bool $hideInFirstPerson = false;

    /**
     * Extra turn about the part's own vertical axis (radians). The body faces -Z,
     * the part kit +Z: asymmetric parts carry pi.
     */
    #[Property]
    public float $restYaw = 0.0;

    /** Chain parts: rest tilt of the limb about the body's front axis (radians). */
    #[Property]
    public float $abduction = 0.0;

    /** Chain parts: the joint's rest flex (radians). */
    #[Property]
    public float $restBend = 0.0;

    /**
     * Where the part moves in the first-person view (character-local metres), so
     * the near plane does not cut chest and shoulders open.
     */
    #[Property]
    public Vec3 $firstPersonOffset;

    /** Extra turn about the left-right axis in the first-person view (radians). */
    #[Property]
    public float $firstPersonPitch = 0.0;

    /** Girth factor (the part's X and Z) in the first-person view. */
    #[Property]
    public float $firstPersonGirth = 1.0;

    /** Scale captured on the first update, restored when the part shows again. */
    public ?Vec3 $baseScale = null;

    public function __construct(
        string $part = '',
        ?Vec3 $pivotOffset = null,
        ?Vec3 $restCenter = null,
        float $swingAmp = 0.0,
        int $swingSign = 0,
        bool $followsPitch = false,
        bool $hideInFirstPerson = false,
        string $chainId = '',
        string $chainRole = self::CHAIN_NONE,
        float $upperLen = 0.0,
        float $lowerLen = 0.0,
        float $restYaw = 0.0,
        float $abduction = 0.0,
        float $restBend = 0.0,
        ?Vec3 $firstPersonOffset = null,
        float $firstPersonPitch = 0.0,
        float $firstPersonGirth = 1.0,
    ) {
        $this->abduction = $abduction;
        $this->restBend = $restBend;
        $this->firstPersonOffset = $firstPersonOffset ?? Vec3::zero();
        $this->firstPersonPitch = $firstPersonPitch;
        $this->firstPersonGirth = $firstPersonGirth;
        $this->part = $part;
        $this->pivotOffset = $pivotOffset ?? Vec3::zero();
        $this->restCenter = $restCenter ?? Vec3::zero();
        $this->swingAmp = $swingAmp;
        $this->swingSign = $swingSign;
        $this->followsPitch = $followsPitch;
        $this->hideInFirstPerson = $hideInFirstPerson;
        $this->chainId = $chainId;
        $this->chainRole = $chainRole;
        $this->upperLen = $upperLen;
        $this->lowerLen = $lowerLen;
        $this->restYaw = $restYaw;
    }
}
