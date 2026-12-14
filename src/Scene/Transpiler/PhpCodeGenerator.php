<?php

declare(strict_types=1);

namespace PHPolygon\Scene\Transpiler;

use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;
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
use ReflectionProperty;
use RuntimeException;

class PhpCodeGenerator
{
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
        foreach ($entities as $entity) {
            $code .= $this->generateEntityCode($entity, '        ', '$builder');
            $code .= "\n";
        }
        $code .= "    }\n";

        $code .= "}\n";

        return $code;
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
     * @param array<string, mixed> $data
     */
    private function generateComponentConstructor(array $data): string
    {
        $class = $data['_class'] ?? null;
        if (!is_string($class)) {
            throw new RuntimeException('Component data missing _class field');
        }

        $short = $this->shortName($class);
        $args = $this->generateConstructorArgs($class, $data);
        $expr = $args === '' ? "new {$short}()" : "new {$short}({$args})";

        // Values the constructor cannot carry — a component that declares its
        // state as public properties instead of constructor parameters, or a
        // property that simply is not a parameter — are assigned afterwards.
        // Without this they would vanish from the generated scene: the data is
        // in the document, the emitted `new Component()` just drops it.
        $assignments = $this->renderPropertyAssignments($class, $data);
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
     * Public, writable properties present in $data that the constructor did not
     * already consume, rendered as `name => php-literal`.
     *
     * @param array<string, mixed> $data
     * @return list<array{name: string, value: string}>
     */
    private function renderPropertyAssignments(string $className, array $data): array
    {
        if (!class_exists($className)) {
            return [];
        }

        $reflection = new ReflectionClass($className);
        $consumed = [];
        $constructor = $reflection->getConstructor();
        if ($constructor !== null) {
            foreach ($constructor->getParameters() as $param) {
                $consumed[$param->getName()] = true;
            }
        }

        $assignments = [];
        foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            $name = $property->getName();
            if ($property->isStatic() || $property->isReadOnly()) {
                continue;
            }
            if (isset($consumed[$name]) || !array_key_exists($name, $data)) {
                continue;
            }

            // A value equal to the declared default carries no information and
            // would only pad every entity in the file.
            $value = $data[$name];
            if ($property->hasDefaultValue() && $property->getDefaultValue() == $value) {
                continue;
            }

            $type = $property->getType();
            $rendered = $this->renderValue($value, $type instanceof ReflectionNamedType ? $type->getName() : null);
            if ($rendered !== null) {
                $assignments[] = ['name' => $name, 'value' => $rendered];
            }
        }

        return $assignments;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function generateConstructorArgs(string $className, array $data): string
    {
        $parts = [];
        foreach ($this->renderTypedArgs($className, $data) as $arg) {
            $parts[] = "{$arg['name']}: {$arg['value']}";
        }

        return implode(', ', $parts);
    }

    /**
     * Render named constructor arguments for $className using the reflected
     * parameter types, so value objects (Vec2/3/4, Quaternion, Color, Rect)
     * are reconstructed with the correct constructor rather than emitted as a
     * raw array. Shared by component and SceneConfig generation.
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

            $type = $param->getType();
            $typeName = $type instanceof ReflectionNamedType ? $type->getName() : null;

            $rendered = $this->renderValue($data[$name], $typeName);
            if ($rendered !== null) {
                $args[] = ['name' => $name, 'value' => $rendered];
            }
        }

        return $args;
    }

    private function renderValue(mixed $value, ?string $typeName): ?string
    {
        if ($value === null) {
            return 'null';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        // Enum-typed param: render the case reference, not the raw scalar.
        if ($typeName !== null && (is_int($value) || is_string($value)) && enum_exists($typeName)) {
            $rendered = $this->renderEnum($value, $typeName);
            if ($rendered !== null) {
                return $rendered;
            }
        }

        if (is_int($value)) {
            // A float target needs a float literal: generated scenes declare
            // strict_types, where passing 64 to a float would be a TypeError.
            // JSON has no way to say "64.0", so whole numbers arrive as ints.
            return $typeName === 'float' ? $this->renderFloat((float)$value) : (string)$value;
        }

        if (is_float($value)) {
            return $this->renderFloat($value);
        }

        if (is_string($value)) {
            return var_export($value, true);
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
                default => $this->renderArray($value),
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
        $items = [];
        foreach ($value as $k => $v) {
            $rendered = $this->renderValue($v, null);
            if ($rendered !== null) {
                if (is_string($k)) {
                    $items[] = var_export($k, true) . " => {$rendered}";
                } else {
                    $items[] = $rendered;
                }
            }
        }
        return '[' . implode(', ', $items) . ']';
    }

    private function renderFloat(float $value): string
    {
        $str = (string)$value;
        if (!str_contains($str, '.') && !str_contains($str, 'E')) {
            $str .= '.0';
        }
        return $str;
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
            if ($member instanceof ReflectionProperty && $member->hasDefaultValue() && $member->getDefaultValue() == $data[$name]) {
                continue;
            }

            $type = $member->getType();
            if (!$type instanceof ReflectionNamedType) {
                continue;
            }

            $typeName = $type->getName();
            if (in_array($typeName, [Vec2::class, Vec3::class, Vec4::class, Quaternion::class, Color::class, Rect::class], true)) {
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
