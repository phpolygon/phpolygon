<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\Hidden;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;

/**
 * What a combatant notices about its opponents. Needs a {@see Health} (the team)
 * and a {@see Transform3D}. {@see \PHPolygon\System\PerceptionSystem} sets
 * {@see $alerted} when an opponent is seen or comes close, when it is hurt, when
 * it hears a shot ({@see Weapon::$noiseRadius}) or when an ally calls for help.
 * It never forgets. What an alerted entity does is the game's business.
 */
#[Serializable]
#[Category('Gameplay')]
class Perception extends AbstractComponent
{
    /** Opponents in view within this distance are noticed. */
    #[Property]
    public float $sightRange;

    /** Opponents this close are noticed even through walls. */
    #[Property]
    public float $proximityRange;

    /** An entity that notices something itself alerts allies within this distance. */
    #[Property]
    public float $callRadius;

    /** Height of the eyes above the position, for line of sight. */
    #[Property]
    public float $eyeHeight;

    // --- runtime state ---

    #[Hidden]
    public bool $alerted = false;

    public function __construct(
        float $sightRange = 25.0,
        float $proximityRange = 8.0,
        float $callRadius = 12.0,
        float $eyeHeight = 0.5,
    ) {
        $this->sightRange = $sightRange;
        $this->proximityRange = $proximityRange;
        $this->callRadius = $callRadius;
        $this->eyeHeight = $eyeHeight;
    }
}
