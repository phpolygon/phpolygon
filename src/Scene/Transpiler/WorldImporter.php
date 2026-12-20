<?php

declare(strict_types=1);

namespace PHPolygon\Scene\Transpiler;

use PHPolygon\Component\NameTag;
use PHPolygon\ECS\Attribute\Serializable;
use PHPolygon\ECS\ComponentInterface;
use PHPolygon\ECS\EntityReferences;
use PHPolygon\ECS\Serializer\AttributeSerializer;
use PHPolygon\ECS\Serializer\SerializerInterface;
use PHPolygon\ECS\UnresolvedReference;
use PHPolygon\ECS\World;
use ReflectionClass;

/**
 * Applies an editor scene-JSON snapshot to a live ECS {@see World} — the
 * reverse of {@see WorldExporter}, i.e. the "editor → game" direction.
 *
 * Spawns each described entity and attaches its deserialized components. It is
 * additive: existing entities are left untouched, so a game can decide whether
 * to {@see World::clear()} first (full replace) or merge into the running world.
 * Entities keep a {@see NameTag} so a later export round-trips their identity.
 */
final class WorldImporter
{
    private SerializerInterface $serializer;

    /** @var list<UnresolvedReference> */
    private array $unresolved = [];

    public function __construct(?SerializerInterface $serializer = null)
    {
        $this->serializer = $serializer ?? new AttributeSerializer;
    }

    /** @return list<UnresolvedReference> of the last {@see apply()} */
    public function unresolvedReferences(): array
    {
        return $this->unresolved;
    }

    /**
     * Entity references ({@see \PHPolygon\ECS\Attribute\EntityRef}) are read as the `id`s of this
     * document and replaced by the created entities' ids.
     *
     * @param  array<string, mixed>  $data  Scene-JSON snapshot (from the editor / WorldExporter).
     * @return array<string, int>  Created entities keyed by name.
     */
    public function apply(World $world, array $data): array
    {
        $created = [];
        /** @var list<array<string, mixed>> $entities */
        $entities = is_array($data['entities'] ?? null) ? $data['entities'] : [];

        // All entities first: a component may refer to one declared later.
        $sourceIds = EntityReferences::documentIds($entities);
        $spawned = [];
        $pairs = [];
        foreach ($entities as $i => $entityData) {
            $spawned[$i] = $world->createEntity();
            $pairs[] = [$sourceIds[$i], $spawned[$i]->id];
        }
        $ids = EntityReferences::idMap($pairs);
        $this->unresolved = [];

        foreach ($entities as $i => $entityData) {
            $entity = $spawned[$i];
            $name = is_string($entityData['name'] ?? null) ? $entityData['name'] : 'entity_'.$entity->id;

            $hasNameTag = false;
            /** @var list<array<string, mixed>> $components */
            $components = is_array($entityData['components'] ?? null) ? $entityData['components'] : [];
            foreach ($components as $componentData) {
                $class = $componentData['_class'] ?? null;
                if (! is_string($class) || ! class_exists($class) || ! $this->isSerializable($class)) {
                    continue;
                }
                $component = $this->serializer->fromArray($componentData, $class);
                if ($component instanceof ComponentInterface) {
                    array_push($this->unresolved, ...EntityReferences::remap($component, $ids, $name));
                    $entity->attach($component);
                    $hasNameTag = $hasNameTag || $component instanceof NameTag;
                }
            }

            // Preserve identity so a re-export names the entity the same way.
            if (! $hasNameTag && ! str_starts_with($name, 'entity_')) {
                $entity->attach(new NameTag($name));
            }

            $created[$name] = $entity->id;
        }
        EntityReferences::report($this->unresolved);

        return $created;
    }

    /**
     * @param  class-string  $class
     */
    private function isSerializable(string $class): bool
    {
        return (new ReflectionClass($class))->getAttributes(Serializable::class) !== [];
    }
}
