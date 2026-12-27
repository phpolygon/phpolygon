<?php

declare(strict_types=1);

namespace PHPolygon\Scene;

use PHPolygon\ECS\ComponentInterface;
use PHPolygon\Support\RestoresCompactly;

class EntityDeclaration
{
    use RestoresCompactly;

    /** @var list<ComponentInterface> */
    private array $components = [];

    /** @var list<EntityDeclaration> */
    private array $children = [];

    /** @var list<string> */
    private array $tags = [];

    private bool $persistent = false;

    private ?string $prefabSource = null;

    /**
     * When this declaration was produced by a prefab's build() as a side entity
     * (not the returned anchor), it is flagged here so the transpiler serializes
     * only the prefab reference on the anchor and skips these — the prefab's
     * build() regenerates them on load. Runtime materialize() ignores the flag
     * (the parts are real entities that must exist at runtime).
     */
    private bool $generatedByPrefab = false;

    /**
     * The authored INPUT a prefab anchor was built from (placement Transform3D +
     * the components fed via {@see Prefab::withAuthored()}), recorded so the
     * transpiler serializes the input rather than build()'s derived output. null
     * for non-prefab declarations.
     *
     * @var list<ComponentInterface>|null
     */
    private ?array $prefabAuthored = null;

    private ?EntityDeclaration $parent = null;

    /** The id this entity has in its source document, see {@see sourceId()}. */
    private ?int $sourceId = null;

    /**
     * Documents the prefab build()s behind this anchor declared it in, innermost first: the id it has
     * there and the components that build() attached, see {@see placeInDocument()}.
     *
     * @var list<array{int, ?int, list<ComponentInterface>}>
     */
    private array $prefabDocuments = [];

    public function __construct(
        private readonly string $name,
        private SceneBuilder $builder,
        private ?int $document = null,
    ) {}

    /**
     * The id this entity goes by inside its document ({@see SceneBuilder::beginDocument()}):
     * what another component of the same document holds in an {@see \PHPolygon\ECS\Attribute\EntityRef}
     * property to mean this entity. Replaced by the live entity id when the document is materialized.
     */
    public function sourceId(int $id): self
    {
        $this->sourceId = $id;
        return $this;
    }

    public function getSourceId(): ?int
    {
        return $this->sourceId;
    }

    /** @internal The document this declaration belongs to, null for one declared by code. */
    public function getDocument(): ?int
    {
        return $this->document;
    }

    /**
     * @internal Hand the anchor a prefab's build() returned over to the document placing the prefab.
     * If build() declared it in a document of its own, the anchor stays a member of that one too:
     * references between it and the prefab's parts resolve there, while the id and the components
     * the placing side gives it (authored input, overrides) belong to the placing document.
     *
     * @param list<ComponentInterface> $authored input of the placing side that build() may have attached
     */
    public function placeInDocument(?int $document, array $authored = []): void
    {
        if ($this->document !== null) {
            $claimed = $authored;
            foreach ($this->prefabDocuments as [, , $components]) {
                array_push($claimed, ...$components);
            }
            $this->prefabDocuments[] = [$this->document, $this->sourceId, array_values(array_filter(
                $this->components,
                static fn(ComponentInterface $component): bool => !in_array($component, $claimed, true),
            ))];
            $this->sourceId = null;
        }
        $this->document = $document;
    }

    /** @internal The document the references of one of this declaration's components belong to. */
    public function documentOf(ComponentInterface $component): ?int
    {
        foreach ($this->prefabDocuments as [$document, , $components]) {
            if (in_array($component, $components, true)) {
                return $document;
            }
        }

        return $this->document;
    }

    /**
     * @internal
     *
     * @return list<array{int, ?int}> document and the id the anchor has in it
     */
    public function getPrefabDocuments(): array
    {
        return array_map(static fn(array $layer): array => [$layer[0], $layer[1]], $this->prefabDocuments);
    }

    /** The id a prefab's build() gave its anchor inside its own document, if it declared one. */
    public function getPrefabSourceId(): ?int
    {
        return $this->prefabDocuments[0][1] ?? null;
    }

    public function with(ComponentInterface $component): self
    {
        $this->components[] = $component;
        return $this;
    }

    /**
     * Replace an already-attached component of the same concrete class, or
     * append it if none is present. Used to apply authored per-instance
     * overrides on top of the components a prefab's build() produced, so the
     * authored value wins without duplicating the component.
     */
    public function withOverride(ComponentInterface $component): self
    {
        foreach ($this->components as $i => $existing) {
            if ($existing::class === $component::class) {
                $this->components[$i] = $component;
                return $this;
            }
        }

        $this->components[] = $component;
        return $this;
    }

    public function child(string $name): EntityDeclaration
    {
        $child = new EntityDeclaration($name, $this->builder, $this->document);
        $child->parent = $this;
        $this->children[] = $child;
        return $child;
    }

    public function end(): EntityDeclaration
    {
        if ($this->parent === null) {
            return $this;
        }
        return $this->parent;
    }

    public function tag(string ...$tags): self
    {
        // A prefab that tags its root and the generated scene that restates the
        // tag must not add up from one save to the next.
        $this->tags = array_values(array_unique([...$this->tags, ...$tags]));
        return $this;
    }

    public function persist(): self
    {
        $this->persistent = true;
        return $this;
    }

    public function entity(string $name): EntityDeclaration
    {
        return $this->builder->entity($name);
    }

    /**
     * @param class-string<\PHPolygon\Scene\PrefabInterface> $prefabClass
     */
    public function prefab(string $prefabClass, string $name): EntityDeclaration
    {
        return $this->builder->prefab($prefabClass, $name);
    }

    // --- Internal API ---

    /**
     * Empty this declaration and its subtree so it can be freed by reference counting: parent and child
     * point at each other, which would otherwise keep the whole tree for the cycle collector.
     */
    public function dispose(): void
    {
        foreach ($this->children as $child) {
            $child->dispose();
        }
        $this->children = [];
        $this->components = [];
        $this->tags = [];
        $this->prefabAuthored = null;
        $this->prefabDocuments = [];
        $this->parent = null;
    }

    /**
     * Hand this declaration and its children over to another builder, whose own documents are numbered first.
     *
     * @internal See {@see SceneBuilder::adopt()}.
     */
    public function moveTo(SceneBuilder $builder, int $documentOffset): void
    {
        $this->builder = $builder;
        if ($this->document !== null) {
            $this->document += $documentOffset;
        }
        foreach ($this->prefabDocuments as $i => [$document, $sourceId, $components]) {
            $this->prefabDocuments[$i] = [$document + $documentOffset, $sourceId, $components];
        }
        foreach ($this->children as $child) {
            $child->moveTo($builder, $documentOffset);
        }
    }

    public function setPrefabSource(string $className): void
    {
        $this->prefabSource = $className;
    }

    public function markGeneratedByPrefab(): void
    {
        $this->generatedByPrefab = true;
    }

    public function isGeneratedByPrefab(): bool
    {
        return $this->generatedByPrefab;
    }

    /**
     * @param list<ComponentInterface> $components
     */
    public function setPrefabAuthored(array $components): void
    {
        $this->prefabAuthored = $components;
    }

    /**
     * @return list<ComponentInterface>|null
     */
    public function getPrefabAuthored(): ?array
    {
        return $this->prefabAuthored;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /** @return list<ComponentInterface> */
    public function getComponents(): array
    {
        return $this->components;
    }

    /** @return list<EntityDeclaration> */
    public function getChildren(): array
    {
        return $this->children;
    }

    /** @return list<string> */
    public function getTags(): array
    {
        return $this->tags;
    }

    public function isPersistent(): bool
    {
        return $this->persistent;
    }

    public function getPrefabSource(): ?string
    {
        return $this->prefabSource;
    }
}
