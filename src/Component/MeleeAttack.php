<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\Hidden;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;

/**
 * A close-range attack with a wind-up that can be dodged. Needs a {@see Health}
 * on the same entity (its team decides who is a target).
 * {@see \PHPolygon\System\MeleeSystem} starts the wind-up when an opponent is in
 * reach and applies the damage if one still is when it ends. All times are
 * fixed-60 Hz ticks.
 */
#[Serializable]
#[Category('Gameplay')]
class MeleeAttack extends AbstractComponent
{
    /** Reach between the two entity positions. */
    #[Property]
    public float $range;

    #[Property]
    public float $damage;

    /** Ticks between the start of the attack and the hit. */
    #[Property]
    public int $windup;

    /** Ticks after a hit or miss before the next attack may start. */
    #[Property]
    public int $cooldown;

    /** Solid colliders between attacker and target prevent the attack. */
    #[Property]
    public bool $requiresLineOfSight;

    // --- runtime state ---

    /** Ticks left until the running attack lands; 0 = no attack running. */
    #[Hidden]
    public int $windingUp = 0;

    #[Hidden]
    public int $recovering = 0;

    public function __construct(
        float $range = 1.5,
        float $damage = 1.0,
        int $windup = 20,
        int $cooldown = 60,
        bool $requiresLineOfSight = true,
    ) {
        $this->range = $range;
        $this->damage = $damage;
        $this->windup = max(1, $windup);
        $this->cooldown = max(0, $cooldown);
        $this->requiresLineOfSight = $requiresLineOfSight;
    }
}
