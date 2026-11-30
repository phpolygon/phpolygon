<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\Serializable;

/**
 * Marks a child of a {@see SignalTrack}'s entity as one item of its pool, for scene content: there no entity id
 * exists yet that {@see SignalTrack::$items} could name. A track without items takes its marked direct children
 * on its first update, in their declared order - the order of {@see SignalTrack::$startDistances}. The track's
 * points are then local to its entity.
 */
#[Serializable]
#[Category('Motion')]
class SignalTrackItem extends AbstractComponent
{
}
