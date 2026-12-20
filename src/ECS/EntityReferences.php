<?php

declare(strict_types=1);

namespace PHPolygon\ECS;

use PHPolygon\ECS\Attribute\EntityRef;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\Log\Log;
use ReflectionClass;
use ReflectionProperty;

/**
 * The entity ids components hold ({@see EntityRef}), and their translation from
 * the ids of a document to the ids of the entities loaded from it.
 */
final class EntityReferences
{
    /** @var array<class-string, list<array{ReflectionProperty, EntityRef}>> */
    private static array $cache = [];

    /**
     * @param class-string $class
     * @return list<array{ReflectionProperty, EntityRef}>
     */
    public static function properties(string $class): array
    {
        if (isset(self::$cache[$class])) {
            return self::$cache[$class];
        }
        $result = [];
        foreach ((new ReflectionClass($class))->getProperties() as $property) {
            $attributes = $property->getAttributes(EntityRef::class);
            if ($attributes !== []) {
                $result[] = [$property, $attributes[0]->newInstance()];
            }
        }

        return self::$cache[$class] = $result;
    }

    /**
     * Replace every reference of $component through $ids, in place. One that is
     * not in $ids is cleared and returned.
     *
     * @param array<int, int> $ids document id => live id
     * @param string $entity name of the owning entity, for the report
     * @return list<UnresolvedReference>
     */
    public static function remap(object $component, array $ids, string $entity): array
    {
        $unresolved = [];
        foreach (self::properties($component::class) as [$property, $ref]) {
            if (!$property->isInitialized($component)) {
                continue;
            }
            $value = $property->getValue($component);
            $missing = static function (int $id) use (&$unresolved, $component, $property, $entity): void {
                $unresolved[] = new UnresolvedReference($entity, $component::class, $property->getName(), $id);
            };

            if (is_int($value)) {
                if ($value === 0) {
                    continue;
                }
                $live = $ids[$value] ?? null;
                if ($live === null) {
                    $missing($value);
                    $type = $property->getType();
                    $live = $type !== null && $type->allowsNull() ? null : 0;
                }
                $property->setValue($component, $live);
            } elseif (is_array($value) && $value !== []) {
                $result = [];
                foreach ($value as $key => $id) {
                    if (!is_int($id) || $id === 0) {
                        $result[$key] = $id;
                    } elseif (isset($ids[$id])) {
                        $result[$key] = $ids[$id];
                    } else {
                        $missing($id);
                        if ($ref->positional) {
                            $result[$key] = 0;
                        }
                    }
                }
                $property->setValue($component, array_is_list($value) ? array_values($result) : $result);
            }
        }

        return $unresolved;
    }

    /**
     * The entity ids a component refers to.
     *
     * @return list<int>
     */
    public static function idsOf(object $component): array
    {
        $ids = [];
        foreach (self::properties($component::class) as [$property]) {
            if ($property->isInitialized($component)) {
                array_push($ids, ...self::idsFrom($property->getValue($component)));
            }
        }

        return $ids;
    }

    /**
     * The entity ids a serialized component (`_class` plus values) refers to.
     *
     * @param array<string, mixed> $data
     * @return list<int>
     */
    public static function idsIn(array $data): array
    {
        $class = $data['_class'] ?? null;
        if (!is_string($class) || !class_exists($class)) {
            return [];
        }
        $ids = [];
        foreach (self::properties($class) as [$property]) {
            $attributes = $property->getAttributes(Property::class);
            $key = ($attributes === [] ? null : $attributes[0]->newInstance()->name) ?? $property->getName();
            array_push($ids, ...self::idsFrom($data[$key] ?? null));
        }

        return $ids;
    }

    /**
     * The id each entity node of a document goes by: its `id`, else the number of
     * an `entity_<id>` name, which is what the exporters call an unnamed entity
     * (documents written before nodes carried ids). A name never takes an id that
     * another node states.
     *
     * @param list<array<string, mixed>> $nodes
     * @return list<?int>
     */
    public static function documentIds(array $nodes): array
    {
        $stated = [];
        foreach ($nodes as $node) {
            if (is_int($node['id'] ?? null)) {
                $stated[$node['id']] = true;
            }
        }

        $result = [];
        foreach ($nodes as $node) {
            $id = is_int($node['id'] ?? null) ? $node['id'] : null;
            $name = $node['name'] ?? null;
            if ($id === null && is_string($name) && preg_match('/^entity_([1-9]\d*)$/', $name, $match) === 1) {
                $id = isset($stated[(int) $match[1]]) ? null : (int) $match[1];
            }
            $result[] = $id;
        }

        return $result;
    }

    /**
     * Document id => live id. An id two entities claim is ambiguous and left out,
     * so references to it are reported instead of picking one.
     *
     * @param list<array{?int, int}> $pairs [document id, live id]
     * @return array<int, int>
     */
    public static function idMap(array $pairs): array
    {
        $map = [];
        $ambiguous = [];
        foreach ($pairs as [$id, $live]) {
            if ($id === null) {
                continue;
            }
            if (isset($map[$id])) {
                $ambiguous[$id] = true;
            }
            $map[$id] = $live;
        }

        return array_diff_key($map, $ambiguous);
    }

    /** @param list<UnresolvedReference> $unresolved */
    public static function report(array $unresolved): void
    {
        foreach ($unresolved as $reference) {
            Log::warning((string) $reference);
        }
    }

    /** @return list<int> */
    private static function idsFrom(mixed $value): array
    {
        $ids = [];
        foreach (is_array($value) ? $value : [$value] as $id) {
            if (is_int($id) && $id !== 0) {
                $ids[] = $id;
            }
        }

        return $ids;
    }
}
