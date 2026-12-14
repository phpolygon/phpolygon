<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;

/**
 * A body a {@see RollerShutter} notices: a carrier, a vehicle, a figure without a
 * character controller. A box of {@see $width} x {@see $height} x {@see $depth} around the
 * entity's position, turned with it. Whether it opens gates is {@see $opens} and the gate's
 * {@see RollerShutter::$openForGroups}; whether it stands in a closing gate's way is
 * {@see $blocks} and {@see RollerShutter::$blockForGroups}.
 *
 * A character with this component is judged by it alone, not by
 * {@see RollerShutter::$openForCharacters} / {@see RollerShutter::$blockForCharacters}.
 */
#[Serializable]
#[Category('Gameplay')]
class GateActivator extends AbstractComponent
{
    /** Full extent along the entity's own X (m). */
    #[Property]
    public float $width = 0.6;

    #[Property]
    public float $height = 1.8;

    /** Full extent along the entity's own Z (m). */
    #[Property]
    public float $depth = 0.6;

    /** Free tag the game chooses (player, npc, vehicle ...); gates may filter by it. */
    #[Property]
    public string $group = '';

    #[Property]
    public bool $opens = true;

    #[Property]
    public bool $blocks = true;

    public function __construct(
        float $width = 0.6,
        float $height = 1.8,
        float $depth = 0.6,
        string $group = '',
        bool $opens = true,
        bool $blocks = true,
    ) {
        $this->width = $width;
        $this->height = $height;
        $this->depth = $depth;
        $this->group = $group;
        $this->opens = $opens;
        $this->blocks = $blocks;
    }
}
