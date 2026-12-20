<?php

declare(strict_types=1);

namespace PHPolygon\ECS\Attribute;

use Attribute;

/**
 * Marks a serialized property that holds entity ids: an `int`, a `?int`, or an
 * array whose values are ids (a list, or a map such as part name => entity).
 *
 * Entity ids only mean something inside the World or document they come from, so
 * every load path replaces them by the ids of the entities it created
 * ({@see \PHPolygon\ECS\EntityReferences}). 0 and null mean "no entity".
 *
 * A reference that cannot be resolved is cleared and reported: a `?int` becomes
 * null, an `int` 0, an array loses the entry - unless the positions of a list
 * mean something ($positional), then the entry becomes 0.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
class EntityRef
{
    public function __construct(
        public readonly bool $positional = false,
    ) {}
}
