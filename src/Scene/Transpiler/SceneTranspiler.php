<?php

declare(strict_types=1);

namespace PHPolygon\Scene\Transpiler;

use PHPolygon\ECS\ComponentInterface;
use PHPolygon\ECS\EntityReferences;
use PHPolygon\ECS\Serializer\AttributeSerializer;
use PHPolygon\Scene\EntityDeclaration;
use PHPolygon\Scene\Scene;
use PHPolygon\Scene\SceneBuilder;
use PHPolygon\Scene\SceneConfig;
use RuntimeException;

class SceneTranspiler
{
    private AttributeSerializer $serializer;

    public function __construct(?AttributeSerializer $serializer = null)
    {
        $this->serializer = $serializer ?? new AttributeSerializer();
    }

    /**
     * Convert a Scene class to a JSON-compatible array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Scene $scene): array
    {
        $builder = new SceneBuilder();
        $scene->build($builder);

        // Skip declarations a prefab's build() emitted: the anchor carries
        // the prefab reference and regenerates them on load.
        $declarations = array_values(array_filter(
            $builder->getDeclarations(),
            static fn(EntityDeclaration $decl): bool => !$decl->isGeneratedByPrefab(),
        ));
        $renumber = $this->renumberDocuments($declarations);

        return [
            '_version' => JsonSceneFormat::VERSION,
            '_scene' => get_class($scene),
            'name' => $scene->getName(),
            'config' => $this->serializer->toArray($scene->getConfig()),
            'systems' => $scene->getSystems(),
            'entities' => array_map(
                fn(EntityDeclaration $decl) => $this->declarationToArray($decl, $renumber),
                $declarations,
            ),
        ];
    }

    /**
     * A scene that loads several documents may use one source id in each, and the
     * result is one document. Only then are ids renumbered.
     *
     * @param list<EntityDeclaration> $declarations
     * @return array<int, array<int, int>> document => source id => id written, empty when no renumbering is needed
     */
    private function renumberDocuments(array $declarations): array
    {
        $pairs = [];
        $queue = $declarations;
        for ($i = 0; $i < count($queue); $i++) {
            array_push($queue, ...$queue[$i]->getChildren());
            $document = $queue[$i]->getDocument();
            $id = $queue[$i]->getSourceId();
            if ($document !== null && $id !== null) {
                $pairs[] = [$document, $id];
            }
        }
        $ids = array_column($pairs, 1);
        $documents = [];
        foreach ($pairs as [$document, $id]) {
            $documents[$id][$document] = true;
        }
        if ($ids === [] || array_filter($documents, static fn(array $owners): bool => count($owners) > 1) === []) {
            return [];
        }

        $next = max($ids);
        $renumber = [];
        $taken = [];
        foreach ($pairs as [$document, $id]) {
            $renumber[$document][$id] ??= isset($taken[$id]) ? ++$next : $id;
            $taken[$id] = true;
        }

        return $renumber;
    }

    /**
     * Convert a Scene class to a JSON string.
     */
    public function toJson(Scene $scene, int $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES): string
    {
        $json = json_encode($this->toArray($scene), $flags);
        if ($json === false) {
            throw new RuntimeException('Failed to encode scene to JSON: ' . json_last_error_msg());
        }
        return $json;
    }

    /**
     * Write a Scene to a JSON file.
     */
    public function toJsonFile(Scene $scene, string $path): void
    {
        file_put_contents($path, $this->toJson($scene));
    }

    /**
     * Convert a JSON array back to PHP Scene source code.
     *
     * @param array<string, mixed> $data
     */
    public function fromArray(array $data): string
    {
        JsonSceneFormat::validate($data);

        $generator = new PhpCodeGenerator();
        return $generator->generate($data);
    }

    /**
     * Convert a JSON string to PHP Scene source code.
     */
    public function fromJson(string $json): string
    {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            throw new RuntimeException('Invalid JSON: ' . json_last_error_msg());
        }
        /** @var array<string, mixed> $data */
        return $this->fromArray($data);
    }

    /**
     * Read a JSON file and produce PHP Scene source code.
     */
    public function fromJsonFile(string $path): string
    {
        $content = file_get_contents($path);
        if ($content === false) {
            throw new RuntimeException("Cannot read file: {$path}");
        }
        return $this->fromJson($content);
    }

    /**
     * @param array<int, array<int, int>> $renumber see {@see renumberDocuments()}
     * @return array<string, mixed>
     */
    private function declarationToArray(EntityDeclaration $decl, array $renumber): array
    {
        // A prefab anchor serializes its authored INPUT (placement + variant /
        // gameplay components), NOT build()'s derived output — the geometry is
        // regenerated by the prefab's build() on load and never inlined here.
        $authored = $decl->getPrefabAuthored();
        $sourceComponents = $authored ?? $decl->getComponents();

        $components = [];
        $document = $decl->getDocument();
        foreach ($sourceComponents as $component) {
            if ($document !== null && $renumber !== []) {
                $component = $this->renumbered($component, $renumber[$document] ?? [], $decl->getName());
            }
            $components[] = $this->serializer->toArray($component);
        }

        $children = [];
        foreach ($decl->getChildren() as $child) {
            $children[] = $this->declarationToArray($child, $renumber);
        }

        $id = $decl->getSourceId();
        if ($id !== null && $document !== null) {
            $id = $renumber[$document][$id] ?? $id;
        }

        return array_filter([
            'id' => $id,
            'name' => $decl->getName(),
            'persistent' => $decl->isPersistent() ?: null,
            'prefab' => $decl->getPrefabSource(),
            'tags' => $decl->getTags() ?: null,
            'components' => $components,
            'children' => $children ?: null,
        ], fn($v) => $v !== null);
    }

    /** @param array<int, int> $ids */
    private function renumbered(ComponentInterface $component, array $ids, string $owner): ComponentInterface
    {
        if (EntityReferences::properties($component::class) === []) {
            return $component;
        }
        $copy = clone $component;
        EntityReferences::report(EntityReferences::remap($copy, $ids, $owner));

        return $copy;
    }
}
