<?php

declare(strict_types=1);

namespace PHPolygon\Scene\Transpiler;

use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;
use PHPolygon\ECS\EntityReferences;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Rect;
use PHPolygon\Math\Vec2;
use PHPolygon\Math\Vec3;
use PHPolygon\Math\Vec4;
use PHPolygon\Rendering\Color;
use PHPolygon\Scene\SceneConfig;
use ReflectionClass;
use ReflectionEnum;
use ReflectionEnumBackedCase;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionType;
use RuntimeException;

class PhpCodeGenerator
{
    private const VALUE_TYPES = [Vec2::class, Vec3::class, Vec4::class, Quaternion::class, Color::class, Rect::class];

    /** @var array<int, true> source ids some component of the scene being generated refers to */
    private array $referencedIds = [];

    public function __construct() {}

    /**
     * Generate PHP Scene source code from a JSON-decoded scene array.
     *
     * @param array<string, mixed> $data
     * @param string       $buildPrelude Raw PHP statements inserted at the top of
     *                                   build() (e.g. asset registration for an
     *                                   imported scene). Already indented.
     * @param list<string> $extraUses    Extra FQNs to import, for classes the
     *                                   prelude references (registries, generators).
     */
    public function generate(array $data, string $buildPrelude = '', array $extraUses = []): string
    {
        $sceneName = is_string($data['name'] ?? null) ? $data['name'] : '';
        $sceneClass = isset($data['_scene']) && is_string($data['_scene']) ? $data['_scene'] : null;
        // Preserve the original class name and namespace when the scene carries
        // its source FQCN (`_scene`), so re-generating an edited scene updates
        // the same class/file. Fall back to deriving a class name from the
        // scene name for scenes authored fresh in the editor.
        $className = $sceneClass !== null && $this->extractClassName($sceneClass) !== ''
            ? $this->extractClassName($sceneClass)
            : $this->nameToClassName($sceneName);
        $namespace = $sceneClass !== null ? $this->extractNamespace($sceneClass) : 'App\\Scene';

        /** @var list<string> $systems */
        $systems = is_array($data['systems'] ?? null) ? $data['systems'] : [];
        /** @var list<array<string, mixed>> $entities */
        $entities = is_array($data['entities'] ?? null) ? $data['entities'] : [];
        /** @var array<string, mixed>|null $config */
        $config = isset($data['config']) && is_array($data['config']) ? $data['config'] : null;

        // Collect all use statements
        $uses = $this->collectUseStatements($entities, $systems, $config);
        if ($extraUses !== []) {
            $uses = array_values(array_unique([...$uses, ...$extraUses]));
            sort($uses);
        }

        $code = "<?php\n\n";
        $code .= "declare(strict_types=1);\n\n";
        $code .= "namespace {$namespace};\n\n";

        foreach ($uses as $use) {
            $code .= "use {$use};\n";
        }
        $code .= "\n";

        $code .= "class {$className} extends Scene\n";
        $code .= "{\n";

        // getName()
        $code .= "    public function getName(): string\n";
        $code .= "    {\n";
        $code .= "        return " . var_export($sceneName, true) . ";\n";
        $code .= "    }\n\n";

        // getConfig() — only if non-default
        if ($config !== null) {
            $configCode = $this->generateConfigMethod($config);
            if ($configCode !== null) {
                $code .= $configCode . "\n";
            }
        }

        // getSystems()
        if (!empty($systems)) {
            $code .= "    public function getSystems(): array\n";
            $code .= "    {\n";
            $code .= "        return [\n";
            foreach ($systems as $system) {
                $short = $this->shortName((string) $system);
                $code .= "            {$short}::class,\n";
            }
            $code .= "        ];\n";
            $code .= "    }\n\n";
        }

        // build()
        $code .= "    public function build(SceneBuilder \$builder): void\n";
        $code .= "    {\n";
        if ($buildPrelude !== '') {
            $code .= rtrim($buildPrelude, "\n") . "\n\n";
        }
        // Entity references need the document scope and the ids they name; a scene
        // without references is written as before.
        $entities = $this->assignSourceIds($entities);
        if ($this->referencedIds !== []) {
            $code .= "        \$builder->beginDocument();\n\n";
        }
        foreach ($entities as $entity) {
            $code .= $this->generateEntityCode($entity, '        ', '$builder');
            $code .= "\n";
        }
        if ($this->referencedIds !== []) {
            $code .= "        \$builder->endDocument();\n";
        }
        $code .= "    }\n";

        $code .= "}\n";

        return $code;
    }

    /**
     * Note every entity's source id under `_sourceId` and collect the ids referred to.
     * The children of a prefab entity are not written, so they count for neither.
     *
     * @param list<array<string, mixed>> $entities
     * @return list<array<string, mixed>>
     */
    private function assignSourceIds(array $entities): array
    {
        $this->referencedIds = [];
        $nodes = [];
        $this->collectWritten($entities, $nodes);
        $ids = EntityReferences::documentIds($nodes);
        $next = 0;

        return $this->withSourceIds($entities, $ids, $next);
    }

    /**
     * @param list<array<string, mixed>> $entities
     * @param list<array<string, mixed>> $nodes out: every entity written, parents first
     */
    private function collectWritten(array $entities, array &$nodes): void
    {
        foreach ($entities as $entity) {
            $nodes[] = $entity;
            $prefab = isset($entity['prefab']) && is_string($entity['prefab']);
            /** @var list<array<string, mixed>> $components */
            $components = is_array($entity['components'] ?? null) ? $entity['components'] : [];
            foreach ($components as $component) {
                // A prefab's placement keeps position, rotation and scale only.
                if ($prefab && ($component['_class'] ?? null) === Transform3D::class) {
                    continue;
                }
                foreach (EntityReferences::idsIn($component) as $id) {
                    $this->referencedIds[$id] = true;
                }
            }
            if (!$prefab && is_array($entity['children'] ?? null)) {
                /** @var list<array<string, mixed>> $children */
                $children = $entity['children'];
                $this->collectWritten($children, $nodes);
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $entities
     * @param list<?int> $ids in the order of {@see collectWritten()}
     * @return list<array<string, mixed>>
     */
    private function withSourceIds(array $entities, array $ids, int &$next): array
    {
        foreach ($entities as $i => $entity) {
            $entity['_sourceId'] = $ids[$next++];
            if (!(isset($entity['prefab']) && is_string($entity['prefab'])) && is_array($entity['children'] ?? null)) {
                /** @var list<array<string, mixed>> $children */
                $children = $entity['children'];
                $entity['children'] = $this->withSourceIds($children, $ids, $next);
            }
            $entities[$i] = $entity;
        }

        return $entities;
    }

    /** @param array<string, mixed> $entity */
    private function sourceIdCall(array $entity, string $indent): string
    {
        $id = $entity['_sourceId'] ?? null;

        return is_int($id) && isset($this->referencedIds[$id]) ? "\n{$indent}    ->sourceId({$id})" : '';
    }

    /**
     * @param array<string, mixed> $entity
     */
    private function generateEntityCode(array $entity, string $indent, string $builderVar): string
    {
        $name = is_string($entity['name'] ?? null) ? $entity['name'] : '';
        $prefab = isset($entity['prefab']) && is_string($entity['prefab']) ? $entity['prefab'] : null;
        $persistent = $entity['persistent'] ?? false;
        /** @var list<string> $tags */
        $tags = is_array($entity['tags'] ?? null) ? $entity['tags'] : [];
        /** @var list<array<string, mixed>> $components */
        $components = is_array($entity['components'] ?? null) ? $entity['components'] : [];
        /** @var list<array<string, mixed>> $children */
        $children = is_array($entity['children'] ?? null) ? $entity['children'] : [];

        if ($prefab !== null) {
            // A prefab entity reconstructs its authored INPUT and lets the
            // prefab's build() regenerate the geometry — the placement Transform3D
            // becomes ->at()/->rotated()/->scaled() and the rest ->withAuthored(),
            // so the variant drives build() rather than being a post-build patch.
            $code = $this->generatePrefabInstanceExpr($prefab, $name, $components, $indent, $builderVar);
        } else {
            $code = "{$indent}{$builderVar}->entity(" . var_export($name, true) . ")";
            foreach ($components as $component) {
                $componentCode = $this->generateComponentConstructor($component);
                $code .= "\n{$indent}    ->with({$componentCode})";
            }
        }

        $code .= $this->sourceIdCall($entity, $indent);

        if ($persistent) {
            $code .= "\n{$indent}    ->persist()";
        }

        foreach ($tags as $tag) {
            $code .= "\n{$indent}    ->tag(" . var_export((string) $tag, true) . ")";
        }

        // Children as chained ->child() calls (non-prefab only: a prefab
        // regenerates its own child geometry in build()).
        if ($prefab === null) {
            foreach ($children as $child) {
                $code .= "\n" . $this->generateChildCode($child, $indent . '    ');
            }
        }

        $code .= ";\n";
        return $code;
    }

    /**
     * Render `$builder->prefabInstance((new Prefab())->at(...)->withAuthored(...), 'Name')`
     * from a prefab entity's authored-input components. The placement Transform3D
     * maps to the fluent transform setters; every other component is fed as a
     * build() input via withAuthored().
     *
     * @param list<array<string, mixed>> $components
     */
    private function generatePrefabInstanceExpr(
        string $prefab,
        string $name,
        array $components,
        string $indent,
        string $builderVar,
    ): string {
        $short = $this->shortName($prefab);

        /** @var array<string, mixed>|null $transform */
        $transform = null;
        $authored = [];
        foreach ($components as $component) {
            $class = is_string($component['_class'] ?? null) ? $component['_class'] : null;
            if ($class === Transform3D::class) {
                $transform = $component;
            } else {
                $authored[] = $component;
            }
        }

        $expr = "(new {$short}())";
        if ($transform !== null) {
            $position = is_array($transform['position'] ?? null) ? $transform['position'] : [];
            $expr .= "->at({$this->renderVec3($position)})";
            if (is_array($transform['rotation'] ?? null)) {
                $expr .= "->rotated({$this->renderQuaternion($transform['rotation'])})";
            }
            if (is_array($transform['scale'] ?? null)) {
                $expr .= "->scaled({$this->renderVec3($transform['scale'])})";
            }
        }
        if ($authored !== []) {
            $args = array_map(
                fn(array $component): string => $this->generateComponentConstructor($component),
                $authored,
            );
            $expr .= '->withAuthored(' . implode(', ', $args) . ')';
        }

        return "{$indent}{$builderVar}->prefabInstance({$expr}, " . var_export($name, true) . ')';
    }

    /**
     * @param array<string, mixed> $child
     */
    private function generateChildCode(array $child, string $indent): string
    {
        $name = is_string($child['name'] ?? null) ? $child['name'] : '';
        /** @var list<array<string, mixed>> $components */
        $components = is_array($child['components'] ?? null) ? $child['components'] : [];
        /** @var list<array<string, mixed>> $children */
        $children = is_array($child['children'] ?? null) ? $child['children'] : [];

        $code = "{$indent}->child(" . var_export($name, true) . ")";

        foreach ($components as $component) {
            $componentCode = $this->generateComponentConstructor($component);
            $code .= "\n{$indent}    ->with({$componentCode})";
        }

        $code .= $this->sourceIdCall($child, $indent);

        if ($child['persistent'] ?? false) {
            $code .= "\n{$indent}    ->persist()";
        }
        /** @var list<string> $tags */
        $tags = is_array($child['tags'] ?? null) ? $child['tags'] : [];
        foreach ($tags as $tag) {
            $code .= "\n{$indent}    ->tag(" . var_export((string) $tag, true) . ")";
        }

        foreach ($children as $grandchild) {
            $code .= "\n" . $this->generateChildCode($grandchild, $indent . '    ');
        }

        // Return to the parent declaration so the next sibling ->child() (or the
        // parent's continued chain) attaches at the right level. child() and
        // with() both return the child, so without this a second sibling would
        // nest under the first.
        $code .= "\n{$indent}->end()";

        return $code;
    }

    /**
     * The expression that rebuilds one component with exactly the values in $data.
     *
     * A constructor argument is used where the parameter means the same as the
     * property of its name. Everything else is assigned afterwards, which is what
     * {@see \PHPolygon\ECS\Serializer\AttributeSerializer::fromArray()} does: a
     * constructor may take `list<Vec3>` or a value object where the property
     * holds the flat form, and then the argument would lose the value or throw.
     * A value that cannot be written either way is an error, never skipped.
     *
     * @param array<string, mixed> $data
     */
    private function generateComponentConstructor(array $data): string
    {
        $class = $data['_class'] ?? null;
        if (!is_string($class)) {
            throw new RuntimeException('Component data missing _class field');
        }

        $short = $this->shortName($class);
        if (!class_exists($class)) {
            if (count($data) > 1) {
                throw new RuntimeException("Cannot write the values of unknown component class {$class}");
            }

            return "new {$short}()";
        }

        $reflection = new ReflectionClass($class);
        $data = $this->keyByPropertyName($reflection, $data);

        $args = [];
        $passed = [];
        foreach ($reflection->getConstructor()?->getParameters() ?? [] as $param) {
            $name = $param->getName();
            if (!array_key_exists($name, $data)) {
                continue;
            }

            $property = $reflection->hasProperty($name) ? $reflection->getProperty($name) : null;
            $matches = $property === null || $this->parameterMatchesProperty($param, $property);
            if (!$matches && $param->isOptional()) {
                continue;
            }
            // A required parameter has to be passed either way. Only a plain
            // array can be handed over safely; it is assigned again below.
            if (!$matches && $this->typeName($param->getType()) !== 'array') {
                throw new RuntimeException("Cannot write {$class}: required parameter \${$name} does not match its property");
            }

            $args[] = "{$name}: " . $this->renderChecked($data[$name], $this->typeName($param->getType()), $class, $name);
            if ($matches) {
                $passed[$name] = true;
            }
        }

        $expr = $args === [] ? "new {$short}()" : "new {$short}(" . implode(', ', $args) . ')';

        $assignments = $this->renderPropertyAssignments($reflection, $data, $passed);
        if ($assignments === []) {
            return $expr;
        }

        $body = "\$c = {$expr};";
        foreach ($assignments as $assignment) {
            $body .= " \$c->{$assignment['name']} = {$assignment['value']};";
        }

        return "(static function (): {$short} { {$body} return \$c; })()";
    }

    /**
     * Whether passing the stored property value to this parameter yields that
     * property. A promoted parameter is the property itself. A plain `array`
     * parameter says nothing about its elements, so it is never trusted.
     */
    private function parameterMatchesProperty(ReflectionParameter $param, ReflectionProperty $property): bool
    {
        if ($param->isPromoted()) {
            return true;
        }

        $type = $this->typeName($param->getType());

        return $type !== 'array' && $type === $this->typeName($property->getType());
    }

    private function typeName(?ReflectionType $type): ?string
    {
        return $type instanceof ReflectionNamedType ? $type->getName() : null;
    }

    /**
     * @param ReflectionClass<object> $reflection
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function keyByPropertyName(ReflectionClass $reflection, array $data): array
    {
        foreach ($reflection->getProperties() as $property) {
            $attributes = $property->getAttributes(Property::class);
            $alias = $attributes === [] ? null : $attributes[0]->newInstance()->name;
            if ($alias !== null && array_key_exists($alias, $data)) {
                $value = $data[$alias];
                unset($data[$alias]);
                $data[$property->getName()] = $value;
            }
        }

        return $data;
    }

    /**
     * Property values the constructor call does not already carry.
     *
     * @param ReflectionClass<object> $reflection
     * @param array<string, mixed> $data
     * @param array<string, true> $passed
     * @return list<array{name: string, value: string}>
     */
    private function renderPropertyAssignments(ReflectionClass $reflection, array $data, array $passed): array
    {
        $parameters = [];
        foreach ($reflection->getConstructor()?->getParameters() ?? [] as $param) {
            $parameters[$param->getName()] = $param;
        }

        $assignments = [];
        foreach ($reflection->getProperties() as $property) {
            $name = $property->getName();
            if ($property->isStatic() || isset($passed[$name]) || !array_key_exists($name, $data)) {
                continue;
            }

            // A value equal to the declared default carries no information and
            // would only pad every entity in the file.
            $value = $data[$name];
            if ($this->isDefault($property, $parameters[$name] ?? null, $value)) {
                continue;
            }

            if (!$property->isPublic() || $property->isReadOnly()) {
                // State that is not serialized is none of the document's business.
                if ($property->getAttributes(Property::class) === []) {
                    continue;
                }
                throw new RuntimeException(
                    "Cannot write {$reflection->getName()}::\${$name}: not a constructor parameter and not writable",
                );
            }

            $assignments[] = [
                'name' => $name,
                'value' => $this->renderChecked($value, $this->typeName($property->getType()), $reflection->getName(), $name),
            ];
        }

        return $assignments;
    }

    private function isDefault(ReflectionProperty $property, ?ReflectionParameter $param, mixed $value): bool
    {
        if (!$property->hasDefaultValue() || !$this->sameValue($property->getDefaultValue(), $value)) {
            return false;
        }
        // The constructor's own default may differ from the declared one; null
        // is its usual way of saying "keep the declared default".
        if ($param === null || !$param->isDefaultValueAvailable()) {
            return true;
        }
        $fallback = $param->getDefaultValue();

        return $fallback === null || $this->sameValue($fallback, $value);
    }

    /** A PHP default against a document value, where JSON has turned 2.0 into 2. */
    private function sameValue(mixed $default, mixed $value): bool
    {
        if ($default instanceof \BackedEnum) {
            return $default->value === $value;
        }
        if ($default instanceof \UnitEnum) {
            return $default->name === $value;
        }
        if (is_float($default) && is_int($value) || is_int($default) && is_float($value)) {
            return (float) $default === (float) $value;
        }
        if (is_array($default) && is_array($value)) {
            if (array_keys($default) !== array_keys($value)) {
                return false;
            }
            foreach ($default as $key => $item) {
                if (!$this->sameValue($item, $value[$key])) {
                    return false;
                }
            }

            return true;
        }

        return $default === $value;
    }

    /**
     * Render named constructor arguments for $className using the reflected
     * parameter types, so value objects (Vec2/3/4, Quaternion, Color, Rect)
     * are reconstructed with the correct constructor rather than emitted as a
     * raw array. Used for SceneConfig.
     *
     * @param array<string, mixed> $data
     * @return list<array{name: string, value: string}>
     */
    private function renderTypedArgs(string $className, array $data): array
    {
        if (!class_exists($className)) {
            return [];
        }

        $constructor = (new ReflectionClass($className))->getConstructor();
        if ($constructor === null) {
            return [];
        }

        $args = [];
        foreach ($constructor->getParameters() as $param) {
            $name = $param->getName();
            if (!array_key_exists($name, $data)) {
                continue;
            }

            $args[] = [
                'name' => $name,
                'value' => $this->renderChecked($data[$name], $this->typeName($param->getType()), $className, $name),
            ];
        }

        return $args;
    }

    private function renderChecked(mixed $value, ?string $typeName, string $class, string $name): string
    {
        return $this->renderValue($value, $typeName) ?? throw new RuntimeException(
            "Cannot write {$class}::\${$name}: " . get_debug_type($value) . " is not a valid {$typeName}",
        );
    }

    /** The PHP literal for one value, or null when the declared type cannot take it. */
    private function renderValue(mixed $value, ?string $typeName): ?string
    {
        if ($value === null) {
            return 'null';
        }

        // Enum-typed: the case reference; an unknown value has no literal.
        if ($typeName !== null && enum_exists($typeName)) {
            return is_int($value) || is_string($value) ? $this->renderEnum($value, $typeName) : null;
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value)) {
            // A float target needs a float literal: generated scenes declare
            // strict_types, where passing 64 to a float would be a TypeError.
            // JSON has no way to say "64.0", so whole numbers arrive as ints.
            return $typeName === 'float' ? $this->renderFloat((float)$value) : (string)$value;
        }

        if (is_float($value)) {
            if ($typeName === 'int') {
                return floor($value) === $value ? (string) (int) $value : null;
            }

            return $this->renderFloat($value);
        }

        if (is_string($value)) {
            return in_array($typeName, self::VALUE_TYPES, true) || in_array($typeName, ['int', 'float', 'bool', 'array'], true)
                ? null
                : var_export($value, true);
        }

        if (is_array($value)) {
            /** @var array<int|string, mixed> $value */
            return match ($typeName) {
                Vec2::class => $this->renderVec2($value),
                Vec3::class => $this->renderVec3($value),
                Vec4::class => $this->renderVec4($value),
                Quaternion::class => $this->renderQuaternion($value),
                Color::class => $this->renderColor($value),
                Rect::class => $this->renderRect($value),
                'array', 'iterable', 'mixed', null => $this->renderArray($value),
                default => null,
            };
        }

        return null;
    }

    /** @param array<int|string, mixed> $value */
    private function renderVec2(array $value): string
    {
        $x = $this->renderFloat($this->toFloat($value['x'] ?? $value[0] ?? 0));
        $y = $this->renderFloat($this->toFloat($value['y'] ?? $value[1] ?? 0));
        return "new Vec2({$x}, {$y})";
    }

    /** @param array<int|string, mixed> $value */
    private function renderVec3(array $value): string
    {
        $x = $this->renderFloat($this->toFloat($value['x'] ?? $value[0] ?? 0));
        $y = $this->renderFloat($this->toFloat($value['y'] ?? $value[1] ?? 0));
        $z = $this->renderFloat($this->toFloat($value['z'] ?? $value[2] ?? 0));
        return "new Vec3({$x}, {$y}, {$z})";
    }

    /** @param array<int|string, mixed> $value */
    private function renderColor(array $value): string
    {
        $r = $this->renderFloat($this->toFloat($value['r'] ?? 1));
        $g = $this->renderFloat($this->toFloat($value['g'] ?? 1));
        $b = $this->renderFloat($this->toFloat($value['b'] ?? 1));
        $a = $this->renderFloat($this->toFloat($value['a'] ?? 1));
        return "new Color({$r}, {$g}, {$b}, {$a})";
    }

    /** @param array<int|string, mixed> $value */
    private function renderVec4(array $value): string
    {
        $x = $this->renderFloat($this->toFloat($value['x'] ?? $value[0] ?? 0));
        $y = $this->renderFloat($this->toFloat($value['y'] ?? $value[1] ?? 0));
        $z = $this->renderFloat($this->toFloat($value['z'] ?? $value[2] ?? 0));
        $w = $this->renderFloat($this->toFloat($value['w'] ?? $value[3] ?? 1));
        return "new Vec4({$x}, {$y}, {$z}, {$w})";
    }

    /** @param array<int|string, mixed> $value */
    private function renderQuaternion(array $value): string
    {
        $x = $this->renderFloat($this->toFloat($value['x'] ?? $value[0] ?? 0));
        $y = $this->renderFloat($this->toFloat($value['y'] ?? $value[1] ?? 0));
        $z = $this->renderFloat($this->toFloat($value['z'] ?? $value[2] ?? 0));
        $w = $this->renderFloat($this->toFloat($value['w'] ?? $value[3] ?? 1));
        return "new Quaternion({$x}, {$y}, {$z}, {$w})";
    }

    /**
     * Render an enum value as a `ShortName::Case` reference. Backed enums match
     * on the backing value, pure enums on the case name. Returns null for an
     * unknown value so the caller falls back to scalar rendering.
     *
     * @param class-string<\UnitEnum> $enumClass
     */
    private function renderEnum(int|string $value, string $enumClass): ?string
    {
        $ref = new ReflectionEnum($enumClass);
        $short = $this->shortName($enumClass);
        foreach ($ref->getCases() as $case) {
            if ($case instanceof ReflectionEnumBackedCase) {
                if ($case->getBackingValue() === $value) {
                    return "{$short}::{$case->getName()}";
                }
            } elseif (is_string($value) && $case->getName() === $value) {
                return "{$short}::{$value}";
            }
        }
        return null;
    }

    /** @param array<int|string, mixed> $value */
    private function renderRect(array $value): string
    {
        $x = $this->renderFloat($this->toFloat($value['x'] ?? $value[0] ?? 0));
        $y = $this->renderFloat($this->toFloat($value['y'] ?? $value[1] ?? 0));
        $w = $this->renderFloat($this->toFloat($value['width'] ?? $value[2] ?? 0));
        $h = $this->renderFloat($this->toFloat($value['height'] ?? $value[3] ?? 0));
        return "new Rect({$x}, {$y}, {$w}, {$h})";
    }

    private function toFloat(mixed $value): float
    {
        if (is_float($value) || is_int($value)) {
            return (float) $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (float) $value;
        }
        return 0.0;
    }

    /** @param array<string|int, mixed> $value */
    private function renderArray(array $value): string
    {
        $isList = array_is_list($value);
        $items = [];
        foreach ($value as $k => $v) {
            $rendered = $this->renderValue($v, null) ?? throw new RuntimeException(
                'Cannot write an array element of type ' . get_debug_type($v),
            );
            $items[] = $isList ? $rendered : var_export($k, true) . " => {$rendered}";
        }
        return '[' . implode(', ', $items) . ']';
    }

    private function renderFloat(float $value): string
    {
        // var_export keeps every digit; a string cast rounds to `precision`.
        return var_export($value, true);
    }

    /**
     * @param array<string, mixed>[] $entities
     * @param string[] $systems
     * @param array<string, mixed>|null $config
     * @return list<string>
     */
    private function collectUseStatements(array $entities, array $systems, ?array $config): array
    {
        $classes = [
            'PHPolygon\\Scene\\Scene',
            'PHPolygon\\Scene\\SceneBuilder',
        ];

        foreach ($systems as $system) {
            $classes[] = $system;
        }

        $this->collectEntityClasses(array_values($entities), $classes);

        if ($config !== null) {
            $classes[] = 'PHPolygon\\Scene\\SceneConfig';
            $configClass = isset($config['_class']) && is_string($config['_class'])
                ? $config['_class']
                : 'PHPolygon\\Scene\\SceneConfig';
            $this->collectValueTypeClasses($configClass, $config, $classes);
        }

        // Deduplicate and sort
        $classes = array_unique($classes);
        sort($classes);

        return $classes;
    }

    /**
     * @param array<array<string, mixed>> $entities
     * @param list<string> $classes
     */
    private function collectEntityClasses(array $entities, array &$classes): void
    {
        foreach ($entities as $entity) {
            if (isset($entity['prefab']) && is_string($entity['prefab'])) {
                $classes[] = $entity['prefab'];
                // ->at()/->rotated()/->scaled() are written even for a
                // placement that leaves a value out.
                $classes[] = Vec3::class;
                $classes[] = Quaternion::class;
            }
            $components = is_array($entity['components'] ?? null) ? $entity['components'] : [];
            foreach ($components as $component) {
                if (!is_array($component)) {
                    continue;
                }
                if (isset($component['_class']) && is_string($component['_class'])) {
                    $componentClass = $component['_class'];
                    $classes[] = $componentClass;
                    /** @var array<string, mixed> $typedComponent */
                    $typedComponent = $component;
                    $this->collectValueTypeClasses($componentClass, $typedComponent, $classes);
                }
            }
            if (isset($entity['children']) && is_array($entity['children'])) {
                /** @var list<array<string, mixed>> $entityChildren */
                $entityChildren = $entity['children'];
                $this->collectEntityClasses($entityChildren, $classes);
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $classes
     */
    private function collectValueTypeClasses(string $componentClass, array $data, array &$classes): void
    {
        if (!class_exists($componentClass)) {
            return;
        }

        $ref = new ReflectionClass($componentClass);

        // Constructor parameters, and the public properties assigned after construction.
        $typed = [];
        foreach ($ref->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            $typed[$property->getName()] = $property;
        }
        foreach ($ref->getConstructor()?->getParameters() ?? [] as $param) {
            $typed[$param->getName()] = $param;
        }

        foreach ($typed as $name => $member) {
            if (!array_key_exists($name, $data)) {
                continue;
            }
            // An assignment that is left out for equalling the default needs no import.
            if ($member instanceof ReflectionProperty && $member->hasDefaultValue() && $this->sameValue($member->getDefaultValue(), $data[$name])) {
                continue;
            }

            $type = $member->getType();
            if (!$type instanceof ReflectionNamedType) {
                continue;
            }

            $typeName = $type->getName();
            if (in_array($typeName, self::VALUE_TYPES, true)) {
                $classes[] = $typeName;
            } elseif (enum_exists($typeName)) {
                $classes[] = $typeName;
            }
        }
    }

    private function shortName(string $fqcn): string
    {
        $parts = explode('\\', $fqcn);
        return end($parts);
    }

    private function extractNamespace(string $fqcn): string
    {
        $pos = strrpos($fqcn, '\\');
        return $pos !== false ? substr($fqcn, 0, $pos) : '';
    }

    private function extractClassName(string $fqcn): string
    {
        $pos = strrpos($fqcn, '\\');
        return $pos !== false ? substr($fqcn, $pos + 1) : $fqcn;
    }

    private function nameToClassName(string $name): string
    {
        return str_replace(' ', '', ucwords(str_replace(['_', '-'], ' ', $name)));
    }

    /**
     * @param array<string, mixed> $config
     */
    private function generateConfigMethod(array $config): ?string
    {
        $configClass = isset($config['_class']) && is_string($config['_class'])
            ? $config['_class']
            : SceneConfig::class;

        // Reflect SceneConfig's parameter types so clearColor / gravity etc.
        // are emitted as new Color(...) / new Vec2(...), not raw arrays.
        $args = $this->renderTypedArgs($configClass, $config);
        if ($args === []) {
            return null;
        }

        $code = "    public function getConfig(): SceneConfig\n";
        $code .= "    {\n";
        $code .= "        return new SceneConfig(\n";

        $lines = [];
        foreach ($args as $arg) {
            $lines[] = "            {$arg['name']}: {$arg['value']}";
        }

        $code .= implode(",\n", $lines) . ",\n";
        $code .= "        );\n";
        $code .= "    }\n";

        return $code;
    }
}
