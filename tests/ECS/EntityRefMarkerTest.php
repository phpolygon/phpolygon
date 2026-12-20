<?php

declare(strict_types=1);

namespace PHPolygon\Tests\ECS;

use PHPolygon\ECS\Attribute\EntityRef;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;
use PHPolygon\ECS\ComponentInterface;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;

/**
 * A serialized property holding entity ids without {@see EntityRef} keeps the
 * ids of the world it was saved from. This looks for such properties.
 *
 * Only what a document can carry counts: #[Property] of a #[Serializable]
 * component. Runtime state (#[Hidden] or unmarked) is written by systems with
 * live ids and never loaded.
 */
class EntityRefMarkerTest extends TestCase
{
    /** Properties that look like entity references and are none. */
    private const NOT_A_REFERENCE = [
        'Health::scoreOnDeath' => 'points, "when this entity dies"',
        'TransportRun::totalItems' => 'a count',
    ];

    public function test_every_id_like_property_is_marked(): void
    {
        $passedAsId = $this->propertiesSystemsPassAsEntityId();
        self::assertContains('source', $this->passedOrKnown($passedAsId), 'the source scan found nothing to work with');

        $unmarked = [];
        $marked = 0;
        foreach ($this->components() as $class) {
            foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
                if ($property->getAttributes(Property::class) === []) {
                    continue;
                }
                if ($property->getAttributes(EntityRef::class) !== []) {
                    $marked++;
                    continue;
                }
                $key = $class->getShortName() . '::' . $property->getName();
                if (!isset(self::NOT_A_REFERENCE[$key]) && $this->looksLikeReference($property, $passedAsId)) {
                    $unmarked[] = $key;
                }
            }
        }

        self::assertGreaterThan(20, $marked);
        self::assertSame([], $unmarked, 'Mark these #[EntityRef], or list them in NOT_A_REFERENCE with the reason.');
    }

    public function test_marked_properties_have_a_type_that_can_be_remapped(): void
    {
        foreach ($this->components() as $class) {
            foreach ($class->getProperties() as $property) {
                if ($property->getAttributes(EntityRef::class) === []) {
                    continue;
                }
                $type = $property->getType();
                self::assertInstanceOf(ReflectionNamedType::class, $type);
                self::assertContains($type->getName(), ['int', 'array'], "{$class->getShortName()}::{$property->getName()}");
            }
        }
    }

    /** @param array<string, true> $passedAsId */
    private function looksLikeReference(ReflectionProperty $property, array $passedAsId): bool
    {
        $type = $property->getType();
        $type = $type instanceof ReflectionNamedType ? $type : null;
        if (!in_array($type?->getName(), ['int', 'array', 'mixed', null], true)) {
            return false;
        }
        $name = $property->getName();

        return preg_match('/(Id|Ids|Entity|Entities)$|[eE]ntity/', $name) === 1
            // An optional number is how a component says "this entity, or none".
            || ($type?->getName() === 'int' && $type->allowsNull())
            || preg_match('/\bentit(y|ies)\b/i', (string) $property->getDocComment()) === 1
            || isset($passedAsId[$name]);
    }

    /** @return array<string, true> property names handed to the World as an entity id */
    private function propertiesSystemsPassAsEntityId(): array
    {
        $names = [];
        foreach (glob(dirname(__DIR__, 2) . '/src/System/*.php') ?: [] as $file) {
            preg_match_all(
                '/->(?:isAlive|tryGetComponent|getComponent|hasComponent|destroyEntity)\(\s*\$\w+->(\w+)\b(?!\()/',
                (string) file_get_contents($file),
                $matches,
            );
            foreach ($matches[1] as $name) {
                if ($name !== 'id') {
                    $names[$name] = true;
                }
            }
        }

        return $names;
    }

    /**
     * @param array<string, true> $passedAsId
     * @return list<string>
     */
    private function passedOrKnown(array $passedAsId): array
    {
        // Sources are resolved through SignalSource, not passed straight on.
        return $passedAsId === [] ? [] : [...array_keys($passedAsId), 'source'];
    }

    /** @return list<ReflectionClass<object>> */
    private function components(): array
    {
        $root = dirname(__DIR__, 2) . '/src';
        $classes = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root)) as $file) {
            /** @var \SplFileInfo $file */
            if ($file->getExtension() !== 'php' || !str_contains((string) file_get_contents($file->getPathname()), '#[Serializable')) {
                continue;
            }
            $class = 'PHPolygon\\' . str_replace(['/', '\\'], '\\', substr($file->getPathname(), strlen($root) + 1, -4));
            if (!class_exists($class)) {
                continue;
            }
            $reflection = new ReflectionClass($class);
            if ($reflection->getAttributes(Serializable::class) !== [] && $reflection->implementsInterface(ComponentInterface::class)) {
                $classes[] = $reflection;
            }
        }

        return $classes;
    }
}
