<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Scene\Transpiler;

use PHPolygon\Scene\EntityDeclaration;
use PHPolygon\Scene\Prefab;
use PHPolygon\Scene\SceneBuilder;

/** The smallest prefab a generated scene can place. */
class PlacedPrefab extends Prefab
{
    public function build(SceneBuilder $builder): EntityDeclaration
    {
        return $builder->entity($this->getInstanceName())->tag('placed');
    }
}
