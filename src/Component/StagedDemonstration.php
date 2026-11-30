<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;
use PHPolygon\Math\Vec3;

/**
 * Optional facts about the demonstration of one progress key, read by
 * {@see \PHPolygon\System\StagedSceneSystem}. One per key (the first one found counts); it can sit
 * on any entity of the area, with or without a transform.
 *
 * - {@see $anchor}: the world position the far-distance rules measure from. Null = the mean
 *   position of the entities that use the key, which is useless for meshes whose geometry is baked
 *   in world space around an identity transform: declare it then.
 * - {@see $duration}: seconds the demonstration lasts. Null = the last time any part of the key
 *   declares (onAt, offAt, a mover's arrival) plus the system's tail. A driver's duration wins
 *   over both.
 */
#[Serializable]
#[Category('Staging')]
class StagedDemonstration extends AbstractComponent
{
    #[Property]
    public string $key = '';

    #[Property(editorHint: 'vec3')]
    public ?Vec3 $anchor = null;

    #[Property]
    public ?float $duration = null;

    public function __construct(string $key = '', ?Vec3 $anchor = null, ?float $duration = null)
    {
        $this->key = $key;
        $this->anchor = $anchor;
        $this->duration = $duration;
    }
}
