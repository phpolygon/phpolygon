<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\Hidden;
use PHPolygon\ECS\Attribute\EntityRef;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;
use PHPolygon\Math\Vec3;

/**
 * A computer-controlled companion that takes orders from a leader entity and
 * shoots at opponents on its own. Driven by {@see \PHPolygon\System\SquadSystem};
 * needs a {@see Transform3D}, {@see Health} (the team), {@see NavMeshAgent} and,
 * to fight, a {@see Weapon}.
 */
#[Serializable]
#[Category('Gameplay')]
class SquadMember extends AbstractComponent
{
    #[Property]
    #[EntityRef]
    public int $leaderId;

    /** Place in the formation, counted from 0. */
    #[Property]
    public int $slot;

    #[Property]
    public SquadOrder $order = SquadOrder::Follow;

    /** Where a move order leads. */
    #[Property(editorHint: 'vec3')]
    public ?Vec3 $target = null;

    /** Whether it may shoot; the game decides, e.g. once the alarm is up. */
    #[Property]
    public bool $weaponsFree = false;

    /** Share of the shots aimed true; the others pass the target. */
    #[Property]
    public float $accuracy;

    /** Opponents further away than this are ignored. */
    #[Property]
    public float $engageRange;

    // --- runtime state ---

    /** Ticks until the next path search. */
    #[Hidden]
    public int $repathIn = 0;

    /** Shots aimed so far, for the spread of misses. */
    #[Hidden]
    public int $aimed = 0;

    public function __construct(int $leaderId = 0, int $slot = 0, float $accuracy = 1.0, float $engageRange = 30.0)
    {
        $this->leaderId = $leaderId;
        $this->slot = max(0, $slot);
        $this->accuracy = $accuracy;
        $this->engageRange = $engageRange;
    }
}
