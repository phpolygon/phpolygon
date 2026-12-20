<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Scene\Transpiler;

use PHPolygon\ECS\Attribute\Property;
use PHPolygon\ECS\Attribute\Serializable;
use PHPolygon\ECS\ComponentInterface;
use PHPolygon\ECS\Serializer\AttributeSerializer;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Rect;
use PHPolygon\Math\Vec2;
use PHPolygon\Math\Vec3;
use PHPolygon\Math\Vec4;
use PHPolygon\Rendering\Color;
use PHPolygon\Scene\Scene;
use PHPolygon\Scene\Transpiler\PhpCodeGenerator;
use PHPolygon\Scene\Transpiler\SceneTranspiler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;

/**
 * Every serializable component of the engine goes document -> generated PHP
 * scene -> document and has to come back with the same values. The component
 * list is discovered from src/, so a new component is covered without being
 * added here; a new array property needs a realistic value in ARRAYS unless its
 * element type is one of the plain ones.
 */
class ComponentCodegenRoundTripTest extends TestCase
{
    /** Values for array properties whose `@var` alone does not say what belongs in them. */
    private const ARRAYS = [
        'FoliageInstances::instances' => [[1.5, 0.25, -2.0, 0.5, 1.25, 2, 0.75]],
        'PosePlayer::bindings' => ['hip' => 3, 'knee' => 4],
        'ProceduralMesh::nodes' => [['id' => 'box', 'type' => 'box', 'params' => ['width' => 2.5]]],
        'ProgressBoard::lines' => [['key' => 'board.line', 'params' => ['n' => 3], 'text' => 'Three']],
        'SkinnedMeshRenderer::parts' => [['mesh' => 'arm', 'material' => 'skin', 'castShadows' => false]],
        'StagedMover::waypoints' => [[0.25, 1.5, 0.0, -1.0], [0.75, 2.5, 1.0, -2.0]],
        'TerrainScatter::sets' => [['meshId' => 'rock', 'materialId' => 'stone', 'matrices' => 'AAAA']],
        'TransportRun::manual' => [2.0, 1.5, 1.25, 3.0, 0.5],
        'TransportRun::machine' => [6.0, 0.5, 0.25, 4.5, 1.5],
    ];

    /** Values a constructor validates, clamps or normalises, so the generic one would not do. */
    private const VALID = [
        'DayNightCycle::dayDuration' => 90.5,
        'Season::yearDuration' => 400.5,
        'SignalSpin::axis' => ['x' => 0.0, 'y' => 0.0, 'z' => -1.0],
        'WaterDisturber::kind' => 'ripple',
    ];

    /** @return iterable<string, array{class-string}> */
    public static function components(): iterable
    {
        $src = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));
        $classes = [];
        foreach ($files as $file) {
            $path = $file->getPathname();
            if (!str_ends_with($path, '.php') || !str_contains((string) file_get_contents($path), '#[Serializable]')) {
                continue;
            }
            $class = 'PHPolygon\\' . str_replace(['/', '\\'], '\\', substr($path, strlen($src) + 1, -4));
            if (!class_exists($class) || !is_subclass_of($class, ComponentInterface::class)) {
                continue;
            }
            $reflection = new ReflectionClass($class);
            if ($reflection->isInstantiable() && $reflection->getAttributes(Serializable::class) !== []) {
                $classes[] = $class;
            }
        }
        sort($classes);
        foreach ($classes as $class) {
            yield substr((string) strrchr($class, '\\'), 1) => [$class];
        }
    }

    public function testDiscoveryFindsTheComponents(): void
    {
        $this->assertGreaterThan(100, iterator_count(self::components()));
    }

    /** @param class-string $class */
    #[DataProvider('components')]
    public function testDefaultsSurvive(string $class): void
    {
        $this->assertRoundTrip($class, $this->defaults($class));
    }

    /** @param class-string $class */
    #[DataProvider('components')]
    public function testNonDefaultValuesSurvive(string $class): void
    {
        $data = $this->defaults($class);
        $changed = $this->nonDefaults($class);
        foreach ($changed as $key => $value) {
            $this->assertNotEquals($data[$key] ?? null, $value, "{$class}::\${$key}: the test value is the default");
        }

        $this->assertRoundTrip($class, array_replace($data, $changed));
    }

    /**
     * One property at a time: a constructor that derives one value from another
     * must not overwrite what the document says, in either direction.
     *
     * @param class-string $class
     */
    #[DataProvider('components')]
    public function testSingleNonDefaultValueSurvives(string $class): void
    {
        $data = $this->defaults($class);
        $cases = [$data];
        foreach ($this->nonDefaults($class) as $key => $value) {
            $cases[] = array_replace($data, [$key => $value]);
        }
        $this->assertRoundTrip($class, ...$cases);
    }

    public function testTagsAndPersistenceOfChildrenSurvive(): void
    {
        $entity = [
            'name' => 'Root',
            'components' => [],
            'children' => [['name' => 'Leaf', 'persistent' => true, 'tags' => ['a'], 'components' => []]],
        ];
        $child = $this->load([$entity])[0]['children'][0];

        $this->assertTrue($child['persistent'] ?? false);
        $this->assertSame(['a'], $child['tags'] ?? []);
    }

    public function testAPrefabPlacementWithoutValuesStillLoads(): void
    {
        $loaded = $this->load([[
            'name' => 'Lamp',
            'prefab' => PlacedPrefab::class,
            'components' => [['_class' => \PHPolygon\Component\Transform3D::class]],
        ]]);

        $this->assertSame(PlacedPrefab::class, $loaded[0]['prefab']);
        // Saving what was loaded must not repeat the tag the prefab sets itself.
        $this->assertSame(['placed'], $this->load($loaded)[0]['tags']);
    }

    public function testAValueThatCannotBeExpressedIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        (new PhpCodeGenerator())->generate(['name' => 'Broken', 'entities' => [[
            'name' => 'Thing',
            'components' => [['_class' => \PHPolygon\Component\Transform3D::class, 'position' => 'typed text']],
        ]]]);
    }

    /**
     * @param class-string $class
     * @param array<string, mixed> ...$cases one entity per case
     */
    private function assertRoundTrip(string $class, array ...$cases): void
    {
        // What the editor holds has been through JSON, where 2.0 is 2.
        $cases = array_map(
            static fn (array $data): array => (array) json_decode((string) json_encode($data), true),
            $cases,
        );
        $entities = [];
        foreach ($cases as $i => $data) {
            $entities[] = ['name' => "E{$i}", 'components' => [$data]];
        }

        $loaded = $this->load($entities);

        foreach ($cases as $i => $data) {
            $this->assertEqualsWithDelta($data, $loaded[$i]['components'][0], 0.0, "{$class}, case {$i}");
        }
    }

    /**
     * Generate a scene, run it, and serialize what it built.
     *
     * @param list<array<string, mixed>> $entities
     * @return list<array<string, mixed>>
     */
    private function load(array $entities): array
    {
        static $run = 0;
        $name = 'Scene' . getmypid() . '_' . (++$run);
        $namespace = 'PHPolygon\\Tests\\Generated';
        $code = (new PhpCodeGenerator())->generate([
            '_scene' => "{$namespace}\\{$name}",
            'name' => $name,
            'entities' => $entities,
        ]);
        $file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "{$name}.php";
        file_put_contents($file, $code);

        set_error_handler(static function (int $severity, string $message) use ($code): never {
            throw new \ErrorException($message . "\n" . $code, 0, $severity);
        });
        try {
            require $file;
            $scene = new ("{$namespace}\\{$name}")();
            $this->assertInstanceOf(Scene::class, $scene);
            $result = (new SceneTranspiler())->toArray($scene);
        } finally {
            restore_error_handler();
            unlink($file);
        }

        /** @var list<array<string, mixed>> $built */
        $built = json_decode((string) json_encode($result['entities']), true);

        return $built;
    }

    /**
     * @param class-string $class
     * @return array<string, mixed>
     */
    private function defaults(string $class): array
    {
        return (new AttributeSerializer())->toArray(new $class());
    }

    /**
     * A non-default value for every serialized property, in document shape.
     *
     * @param class-string $class
     * @return array<string, mixed>
     */
    private function nonDefaults(string $class): array
    {
        $defaults = $this->defaults($class);
        $short = substr((string) strrchr($class, '\\'), 1);
        $values = [];
        foreach ((new ReflectionClass($class))->getProperties() as $property) {
            $attributes = $property->getAttributes(Property::class);
            if ($attributes === []) {
                continue;
            }
            $key = $attributes[0]->newInstance()->name ?? $property->getName();
            $values[$key] = self::VALID["{$short}::{$property->getName()}"]
                ?? $this->nonDefault($short, $property, $defaults[$key] ?? null);
        }

        return $values;
    }

    private function nonDefault(string $short, ReflectionProperty $property, mixed $default): mixed
    {
        $type = $property->getType();
        $this->assertInstanceOf(\ReflectionNamedType::class, $type, "{$short}::\${$property->getName()} has no single type");
        $typeName = $type->getName();

        if (enum_exists($typeName)) {
            foreach ($typeName::cases() as $case) {
                $value = $case instanceof \BackedEnum ? $case->value : $case->name;
                if ($value !== $default) {
                    return $value;
                }
            }
            $this->fail("{$typeName} has a single case");
        }

        return match ($typeName) {
            'bool' => $default !== true,
            'int' => $default === 7 ? 8 : 7,
            // More digits than PHP's `precision` prints.
            'float' => $default === 0.30000000000000004 ? 2.5 : 0.30000000000000004,
            'string' => 'value_' . $property->getName(),
            'array' => $this->arrayValue($short, $property),
            Vec2::class => (new Vec2(1.5, -2.5))->toArray(),
            Vec3::class => (new Vec3(1.5, -2.5, 3.5))->toArray(),
            Vec4::class => (new Vec4(1.5, -2.5, 3.5, 0.5))->toArray(),
            Quaternion::class => (new Quaternion(0.5, -0.5, 0.5, -0.5))->toArray(),
            Color::class => (new Color(0.125, 0.25, 0.375, 0.5))->toArray(),
            Rect::class => (new Rect(1.5, 2.5, 3.5, 4.5))->toArray(),
            default => $this->fail("{$short}::\${$property->getName()}: no test value for {$typeName}"),
        };
    }

    /** @return array<array-key, mixed> */
    private function arrayValue(string $short, ReflectionProperty $property): array
    {
        $key = "{$short}::{$property->getName()}";
        if (isset(self::ARRAYS[$key])) {
            return self::ARRAYS[$key];
        }
        preg_match('/@var\s+(list<\w+>|array<\w+,\s*\w+>)/', (string) $property->getDocComment(), $match);

        return match ($match[1] ?? '') {
            'list<float>' => [1.5, -2.25, 3.0, 4.5, 5.25, 6.75],
            'list<int>' => [3, 4],
            'list<string>' => ['alpha', "it's beta"],
            'array<string, bool>' => ['door' => true, 'lamp' => false],
            'array<string, float>' => ['speed' => 1.5, 'load' => 3.25],
            default => $this->fail("{$key} needs a realistic value in ARRAYS"),
        };
    }
}
