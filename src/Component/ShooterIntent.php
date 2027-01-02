<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;

/**
 * What a first-person {@see ShooterController} wants to do in the coming tick, as
 * data. With this component on the entity, {@see \PHPolygon\System\ShooterControllerSystem}
 * reads no input device and does not touch the cursor: whoever owns the entity
 * (a local input system, a bot, a network host applying a client's commands)
 * writes the intent. Values persist until overwritten.
 */
#[Serializable]
#[Category('Gameplay')]
class ShooterIntent extends AbstractComponent
{
    /** Strafe, -1 (left) to 1 (right). */
    #[Property]
    public float $moveRight;

    /** Walk, -1 (back) to 1 (forward). */
    #[Property]
    public float $moveForward;

    /** Absolute view yaw in radians. */
    #[Property]
    public float $yaw;

    /** Absolute view pitch in radians, clamped by the controller system. */
    #[Property]
    public float $pitch;

    /** Whether the trigger is held. */
    #[Property]
    public bool $fire;

    /** Whether the owner wants to clear a weapon malfunction ({@see WeaponReliability}). */
    #[Property]
    public bool $clearMalfunction;

    /** Whether the owner wants to reload ({@see WeaponMagazine}). */
    #[Property]
    public bool $reload;

    /** Whether the jump key is held; one press is one jump ({@see ShooterController::$jumpSpeed}). */
    #[Property]
    public bool $jump;

    /** Whether the owner wants to run ({@see ShooterController::$sprintFactor}). */
    #[Property]
    public bool $sprint;

    public function __construct(
        float $moveRight = 0.0,
        float $moveForward = 0.0,
        float $yaw = 0.0,
        float $pitch = 0.0,
        bool $fire = false,
        bool $clearMalfunction = false,
        bool $reload = false,
        bool $jump = false,
        bool $sprint = false,
    ) {
        $this->moveRight = $moveRight;
        $this->moveForward = $moveForward;
        $this->yaw = $yaw;
        $this->pitch = $pitch;
        $this->fire = $fire;
        $this->clearMalfunction = $clearMalfunction;
        $this->reload = $reload;
        $this->jump = $jump;
        $this->sprint = $sprint;
    }
}
