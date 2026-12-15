<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\Serializable;

/**
 * Marks a child of a {@see TransportRun}'s carrier as one item of its cargo pool, in
 * declared order, when the run lists no entity ids (scene content has none yet).
 */
#[Serializable]
#[Category('Motion')]
class TransportItem extends AbstractComponent
{
}
