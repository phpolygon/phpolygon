<?php

declare(strict_types=1);

namespace PHPolygon\ECS;

/** An entity reference that named no entity of its document, and was cleared. */
final class UnresolvedReference
{
    public function __construct(
        /** Name of the entity holding the component. */
        public readonly string $entity,
        /** @var class-string */
        public readonly string $component,
        public readonly string $property,
        /** The id as it stood in the document. */
        public readonly int $reference,
    ) {}

    public function __toString(): string
    {
        return "unresolved entity reference {$this->reference} in {$this->component}::\${$this->property} of '{$this->entity}'";
    }
}
