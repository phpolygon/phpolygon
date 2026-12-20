<?php

declare(strict_types=1);

namespace PHPolygon\Scene\Transpiler;

use PHPolygon\Component\NameTag;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\ComponentInterface;
use PHPolygon\ECS\Entity;
use PHPolygon\ECS\EntityReferences;
use PHPolygon\ECS\Serializer\AttributeSerializer;
use PHPolygon\ECS\Serializer\SerializerInterface;
use PHPolygon\ECS\UnresolvedReference;
use PHPolygon\ECS\World;
use ReflectionClass;
use PHPolygon\ECS\Attribute\Serializable;

/**
 * Instantiate a {@see PrefabDocument} into a live ECS {@see World} — the
 * reverse of {@see PrefabExporter}, and the piece {@see WorldImporter} does not
 * cover (it applies only a flat entity list and ignores `children`).
 *
 * Each node becomes an entity with its deserialized components; the tree's
 * parent/child links are rewired with fresh entity ids through Transform3D so
 * a prefab can be stamped in any number of times. Other entity references
 * ({@see \PHPolygon\ECS\Attribute\EntityRef}) are resolved through the nodes'
 * `id`s; one that names no node is cleared and reported. Pass a $namePrefix to keep
 * NameTags unique across copies.
 */
final class PrefabInstantiator
{
    private SerializerInterface $serializer;

    /** @var list<UnresolvedReference> */
    private array $unresolved = [];

    public function __construct(?SerializerInterface $serializer = null)
    {
        $this->serializer = $serializer ?? new AttributeSerializer();
    }

    /** @return list<UnresolvedReference> of the last {@see instantiate()} */
    public function unresolvedReferences(): array
    {
        return $this->unresolved;
    }

    /**
     * @param array<string, mixed> $prefab
     * @return int the root entity id
     */
    public function instantiate(World $world, array $prefab, string $namePrefix = ''): int
    {
        PrefabDocument::validate($prefab);

        /** @var array<string, mixed> $root */
        $root = $prefab['root'];

        // All entities first: a component may refer to a node further down.
        $nodes = [];
        $parents = [];
        $this->collectNodes($root, null, $nodes, $parents);
        $spawned = [];
        $pairs = [];
        $sourceIds = EntityReferences::documentIds($nodes);
        foreach ($nodes as $i => $node) {
            $spawned[$i] = $world->createEntity();
            $pairs[] = [$sourceIds[$i], $spawned[$i]->id];
        }
        $ids = EntityReferences::idMap($pairs);

        $this->unresolved = [];
        foreach ($nodes as $i => $node) {
            $parent = $parents[$i];
            $this->instantiateNode($world, $spawned[$i], $node, $parent === null ? null : $spawned[$parent]->id, $ids, $namePrefix);
        }
        EntityReferences::report($this->unresolved);

        return $spawned[0]->id;
    }

    /**
     * Flatten the node tree, parents before children.
     *
     * @param array<string, mixed> $node
     * @param list<array<string, mixed>> $nodes
     * @param list<?int> $parents index of each node's parent in $nodes
     */
    private function collectNodes(array $node, ?int $parent, array &$nodes, array &$parents): void
    {
        $index = count($nodes);
        $nodes[] = $node;
        $parents[] = $parent;

        /** @var list<mixed> $children */
        $children = is_array($node['children'] ?? null) ? $node['children'] : [];
        foreach ($children as $childNode) {
            if (is_array($childNode)) {
                /** @var array<string, mixed> $childNode */
                $this->collectNodes($childNode, $index, $nodes, $parents);
            }
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param array<int, int> $ids source id => live id
     */
    private function instantiateNode(World $world, Entity $entity, array $node, ?int $parentEntityId, array $ids, string $namePrefix): void
    {
        $name = is_string($node['name'] ?? null) ? $node['name'] : 'entity_' . $entity->id;

        $transform = null;
        /** @var list<array<string, mixed>> $components */
        $components = is_array($node['components'] ?? null) ? $node['components'] : [];
        foreach ($components as $componentData) {
            $class = $componentData['_class'] ?? null;
            if (!is_string($class) || !class_exists($class) || !$this->isSerializable($class)) {
                continue;
            }

            $component = $this->serializer->fromArray($componentData, $class);
            if (!$component instanceof ComponentInterface) {
                continue;
            }

            // Name identity comes from the node, not a duplicated NameTag.
            if ($component instanceof NameTag) {
                continue;
            }

            if ($component instanceof Transform3D) {
                // Drop any stale ids; the live hierarchy is rewired below.
                $component->parentEntityId = null;
                $component->childEntityIds = [];
                $transform = $component;
            }

            array_push($this->unresolved, ...EntityReferences::remap($component, $ids, $namePrefix . $name));
            $entity->attach($component);
        }

        $entity->attach(new NameTag($namePrefix . $name));

        // Rewire the live parent/child link (only possible when both ends have
        // a Transform3D to carry the relationship).
        if ($parentEntityId !== null && $transform !== null) {
            $parentTransform = $world->tryGetComponent($parentEntityId, Transform3D::class);
            if ($parentTransform instanceof Transform3D) {
                $parentTransform->addChild($transform, $entity->id, $parentEntityId);
            }
        }
    }

    /**
     * @param class-string $class
     */
    private function isSerializable(string $class): bool
    {
        return (new ReflectionClass($class))->getAttributes(Serializable::class) !== [];
    }
}
