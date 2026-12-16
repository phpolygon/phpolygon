<?php

declare(strict_types=1);

namespace PHPolygon\Component;

use PHPolygon\ECS\AbstractComponent;
use PHPolygon\ECS\Attribute\Category;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;

/**
 * Marks a descendant of a {@see Crane} as one of its parts, so a declared scene needs no entity ids.
 */
#[Serializable]
#[Category('Motion')]
class CranePart extends AbstractComponent
{
    public const string BRIDGE = 'bridge';
    public const string TROLLEY = 'trolley';
    public const string HOOK = 'hook';
    public const string ROPE = 'rope';
    public const string LOAD = 'load';

    #[Property]
    public string $role;

    public function __construct(string $role = self::HOOK)
    {
        $this->role = $role;
    }
}