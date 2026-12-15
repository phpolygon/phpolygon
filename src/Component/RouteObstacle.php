<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;

/**
 * Something a {@see RouteFollower} has to wait for that is neither a character, a gate
 * activator, a dynamic rigid body nor another follower: a barrier, a parked machine, a
 * figure moved by script. A box around the entity's position, turned with it.
 */
#[Serializable]
#[Category('Motion')]
class RouteObstacle extends AbstractComponent
{
    /** Full extent along the entity's own X (m). */
    #[Property]
    public float $width = 0.6;

    #[Property]
    public float $height = 1.8;

    /** Full extent along the entity's own Z (m). */
    #[Property]
    public float $depth = 0.6;

    public function __construct(float $width = 0.6, float $height = 1.8, float $depth = 0.6)
    {
        $this->width = $width;
        $this->height = $height;
        $this->depth = $depth;
    }
}
