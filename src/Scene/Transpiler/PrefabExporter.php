<?php

declare(strict_types=1);

namespace PHPolygon\Scene\Transpiler;

use PHPolygon\Component\NameTag;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\EntityReferences;
use PHPolygon\ECS\Serializer\AttributeSerializer;
use PHPolygon\ECS\Serializer\SerializerInterface;
use PHPolygon\ECS\UnresolvedReference;
use PHPolygon\ECS\World;

/**
 * Serialize a live entity subtree into a reusable {@see PrefabDocument} — the
 * reverse of {@see PrefabInstantiator}.
 *
 * Starting at the root entity, it walks Transform3D child links and emits a
 * nested `{ name, components, children }` tree. An entity's NameTag becomes the
 * node `name` (not duplicated as a component), and Transform3D's runtime
 * parent/child ids are stripped — the hierarchy is captured by the nesting so
 * the prefab is position-/id-independent. Other entity references
 * ({@see \PHPolygon\ECS\Attribute\EntityRef}) keep their value and the node they
 * point at carries it as its `id`; one that leaves the subtree cannot be part of
 * a prefab, it is cleared and reported.
 */
final class PrefabExporter
{
    private SerializerInterface $serializer;

    /** @var list<UnresolvedReference> */
    private array $unresolved = [];

    /** @var array<int, int> the subtree's entity ids, mapped to themselves */
    private array $subtree = [];

    /** @var array<int, true> entity ids some exported component refers to */
    private array $referenced = [];

    public function __construct(?SerializerInterface $serializer = null)
    {
        $this->serializer = $serializer ?? new AttributeSerializer();
    }

    /** @return list<UnresolvedReference> of the last {@see export()} */
    public function unresolvedReferences(): array
    {
        return $this->unresolved;
    }

    /**
     * @return array<string, mixed> prefab document (pass to json_encode)
     */
    public function export(World $world, int $rootEntityId, ?string $name = null): array
    {
        $this->unresolved = [];
        $this->referenced = [];
        $this->subtree = [];
        $this->collectSubtree($world, $rootEntityId);

        $root = $this->exportNode($world, $rootEntityId);
        $this->markReferenced($root);
        EntityReferences::report($this->unresolved);

        return [
            '_version' => PrefabDocument::VERSION,
            'name' => $name ?? (is_string($root['name']) ? $root['name'] : 'prefab'),
            'root' => $root,
        ];
    }

    private function collectSubtree(World $world, int $entityId): void
    {
        $this->subtree[$entityId] = $entityId;
        foreach ($world->tryGetComponent($entityId, Transform3D::class)->childEntityIds ?? [] as $childId) {
            if ($world->isAlive($childId)) {
                $this->collectSubtree($world, $childId);
            }
        }
    }

    /**
     * Keep the `id` of referenced nodes only, so a prefab without references does
     * not depend on the world it came from.
     *
     * @param array<string, mixed> $node
     */
    private function markReferenced(array &$node): void
    {
        if (!is_int($node['id']) || !isset($this->referenced[$node['id']])) {
            unset($node['id']);
        }
        if (isset($node['children']) && is_array($node['children'])) {
            foreach ($node['children'] as &$child) {
                /** @var array<string, mixed> $child */
                $this->markReferenced($child);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function exportNode(World $world, int $entityId): array
    {
        $name = 'entity_' . $entityId;
        $components = [];
        $childIds = [];

        foreach ($world->getEntityComponents($entityId) as $component) {
            if ($component instanceof NameTag) {
                $name = $component->name;
                continue;
            }

            if (!$component instanceof Transform3D && EntityReferences::properties($component::class) !== []) {
                $component = clone $component;
                array_push($this->unresolved, ...EntityReferences::remap($component, $this->subtree, $name));
                foreach (EntityReferences::idsOf($component) as $id) {
                    $this->referenced[$id] = true;
                }
            }

            $data = $this->serializer->toArray($component);

            if ($component instanceof Transform3D) {
                $childIds = $component->childEntityIds;
                // Hierarchy is structural in the prefab, not id-based.
                unset($data['parentEntityId'], $data['childEntityIds']);
            }

            $components[] = $data;
        }

        $node = [
            'id' => $entityId,
            'name' => $name,
            'components' => $components,
        ];

        $children = [];
        foreach ($childIds as $childId) {
            if ($world->isAlive($childId)) {
                $children[] = $this->exportNode($world, $childId);
            }
        }
        if ($children !== []) {
            $node['children'] = $children;
        }

        return $node;
    }
}
