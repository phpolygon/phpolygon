<?php

declare(strict_types=1);

namespace PHPolygon\Scene;

use PHPolygon\Runtime\Heartbeat;
use PHPolygon\Runtime\Warmup\Slice;
use PHPolygon\Component\NameTag;
use PHPolygon\Component\Transform2D;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\ComponentInterface;
use PHPolygon\ECS\Entity;
use PHPolygon\ECS\EntityReferences;
use PHPolygon\ECS\UnresolvedReference;
use PHPolygon\ECS\World;

class SceneBuilder
{
    /** @var list<EntityDeclaration> */
    private array $declarations = [];

    private ?PrefabRegistry $prefabRegistry = null;

    /** Documents opened so far; 0 = every declaration was written by code. */
    private int $documentCount = 0;

    /** @var list<int> */
    private array $openDocuments = [];

    /** @var list<array{int, ComponentInterface, string}> document, live component, entity name */
    private array $documentComponents = [];

    /** @var array<int, list<array{?int, int}>> document => [source id, live id] */
    private array $documentIds = [];

    /** @var list<array{int, int}> parent/child links held back until the document ids are resolved */
    private array $pendingLinks = [];

    /** @var list<UnresolvedReference> */
    private array $unresolved = [];

    /**
     * Declare what follows as one authored document (a scene or prefab file): the entity ids its
     * components hold are document ids, matched against {@see EntityDeclaration::sourceId()} and
     * replaced by live ids on materialization. One that matches nothing is cleared and reported.
     * Components declared outside of a document keep their ids as they are (live ids).
     */
    public function beginDocument(): void
    {
        $this->openDocuments[] = ++$this->documentCount;
    }

    public function endDocument(): void
    {
        if (array_pop($this->openDocuments) === null) {
            throw new \LogicException('SceneBuilder::endDocument() without beginDocument().');
        }
    }

    /** @return list<UnresolvedReference> of the last materialization */
    public function unresolvedReferences(): array
    {
        return $this->unresolved;
    }

    private function currentDocument(): ?int
    {
        return $this->openDocuments === [] ? null : $this->openDocuments[count($this->openDocuments) - 1];
    }

    public function entity(string $name): EntityDeclaration
    {
        Heartbeat::beat();
        Slice::point();
        $decl = new EntityDeclaration($name, $this, $this->currentDocument());
        $this->declarations[] = $decl;
        return $decl;
    }

    /**
     * @param class-string<PrefabInterface> $prefabClass
     */
    public function prefab(string $prefabClass, string $name): EntityDeclaration
    {
        /** @var PrefabInterface $prefab */
        $prefab = new $prefabClass();
        $decl = $this->buildPrefab($prefab);
        $decl->setPrefabSource($prefabClass);
        return $decl;
    }

    /**
     * Attach a prefab registry so {@see prefabByName()} can resolve prefabs by
     * their registered name (as opposed to {@see prefab()}, which is handed a
     * class-string directly).
     */
    public function setPrefabRegistry(?PrefabRegistry $registry): void
    {
        $this->prefabRegistry = $registry;
    }

    public function getPrefabRegistry(): ?PrefabRegistry
    {
        return $this->prefabRegistry;
    }

    /**
     * Resolve a prefab by its registered name (via the attached
     * {@see PrefabRegistry}), build it under $entityName, and tag the resulting
     * declaration with its source class so the transpiler can round-trip it.
     */
    public function prefabByName(string $name, string $entityName): EntityDeclaration
    {
        if ($this->prefabRegistry === null) {
            throw new \LogicException(
                'SceneBuilder has no PrefabRegistry; call setPrefabRegistry() before prefabByName().'
            );
        }

        $prefab = $this->prefabRegistry->create($name);

        return $this->prefabInstance($prefab, $entityName);
    }

    /**
     * Build an already-constructed prefab instance under $entityName and tag the
     * resulting declaration with its source class.
     *
     * This is the seam the JSON scene loader uses: it constructs the prefab,
     * feeds it authored components via {@see Prefab::withAuthored()} and a name
     * via {@see Prefab::named()}, then hands the configured instance here so its
     * build() runs against this builder. Geometry therefore always comes from
     * the prefab's PHP build(), never from stored JSON.
     */
    public function prefabInstance(PrefabInterface $prefab, ?string $entityName = null): EntityDeclaration
    {
        if ($prefab instanceof Prefab) {
            if ($entityName !== null) {
                $prefab->named($entityName);
            }
            $prefab->bindBuilder($this);
        }

        $startIndex = count($this->declarations);
        $decl = $this->buildPrefab($prefab);
        $decl->setPrefabSource($prefab::class);

        // Flag every OTHER declaration build() emitted (the geometry parts) as
        // prefab-generated so the transpiler serializes only the anchor reference
        // and regenerates the parts from build() on load. Runtime materialize()
        // ignores the flag, so the parts still exist in the live world.
        $count = count($this->declarations);
        for ($i = $startIndex; $i < $count; $i++) {
            if ($this->declarations[$i] !== $decl) {
                $this->declarations[$i]->markGeneratedByPrefab();
            }
        }

        // Record the authored INPUT (placement + the components fed via
        // withAuthored) so serialization stores the input, not build()'s derived
        // output. This is what makes the round-trip clean: reload feeds the same
        // input back into build().
        if ($prefab instanceof Prefab) {
            $authored = [
                new Transform3D($prefab->getPosition(), $prefab->getRotation(), $prefab->getScale()),
                ...array_values(array_filter(
                    $prefab->getAuthored(),
                    static fn ($c): bool => !$c instanceof Transform3D,
                )),
            ];
            $decl->setPrefabAuthored($authored);
        }

        return $decl;
    }

    /**
     * A prefab's build() is code, not part of the document placing it: only the anchor it returns
     * belongs to that document. A build() whose parts refer to each other declares them in a
     * document of its own ({@see beginDocument()}), which the anchor stays a member of.
     *
     * @internal Also called by {@see Prefab::place()}.
     */
    public function buildPrefab(PrefabInterface $prefab): EntityDeclaration
    {
        $open = $this->openDocuments;
        $this->openDocuments = [];
        try {
            $decl = $prefab->build($this);
        } finally {
            $this->openDocuments = $open;
        }
        $decl->placeInDocument($this->currentDocument(), $prefab instanceof Prefab ? $prefab->getAuthored() : []);

        return $decl;
    }

    /**
     * Bind a Prefab instance to this builder so its modifier chain can finish
     * with `->place(...)`. Returns the same instance for fluent chaining.
     *
     * @template T of Prefab
     * @param T $prefab
     * @return T
     */
    public function spawn(Prefab $prefab): Prefab
    {
        $prefab->bindBuilder($this);
        return $prefab;
    }

    /** @return list<EntityDeclaration> */
    public function getDeclarations(): array
    {
        return $this->declarations;
    }

    /**
     * Take over every declaration of another builder, in order and behind the own ones; the other one is empty
     * afterwards. Its documents stay apart from those of this builder.
     */
    public function adopt(SceneBuilder $other): void
    {
        if ($other === $this) {
            throw new \LogicException('SceneBuilder::adopt() cannot take over its own declarations.');
        }
        if ($other->openDocuments !== []) {
            throw new \LogicException('SceneBuilder::adopt() of a builder with an open document.');
        }
        foreach ($other->declarations as $decl) {
            $decl->moveTo($this, $this->documentCount);
            $this->declarations[] = $decl;
        }
        $this->documentCount += $other->documentCount;
        $other->declarations = [];
        $other->documentCount = 0;
    }

    /**
     * Materialize all declarations into a World, returning created entity IDs.
     *
     * @return array<string, int> Map of declaration name => entity ID
     */
    public function materialize(World $world): array
    {
        $map = [];
        $this->resetReferences();
        foreach ($this->declarations as $decl) {
            $this->materializeDeclaration($decl, $world, null, $map);
            Heartbeat::beat();
        }
        $this->resolveReferences($world);
        return $map;
    }

    /**
     * Materialize all declarations and let go of each one as soon as its entity exists.
     *
     * The declarations of a large scene (tens of thousands of entities, a few KB each) otherwise stay
     * alive next to the entities they produced, for as long as the caller holds the builder – through
     * onLoad and the rest of a loader. Here the peak falls to "all declarations" instead of "all
     * declarations plus all entities", and the builder is empty afterwards. The components are still
     * cloned, so a component object a scene kept a reference to is not the one in the world.
     *
     * @param array<string, true> $persistentNames out: names of the persistent top-level declarations
     * @return array<string, int> Map of declaration name => entity ID
     */
    public function materializeAndRelease(World $world, array &$persistentNames = []): array
    {
        $map = [];
        // Popped from the end of a reversed copy: each declaration is let go of as it is done, in declaration order.
        $pending = array_reverse($this->declarations);
        $this->declarations = [];
        $this->resetReferences();
        while (($decl = array_pop($pending)) !== null) {
            $this->materializeDeclaration($decl, $world, null, $map);
            if ($decl->isPersistent()) {
                $persistentNames[$decl->getName()] = true;
            }
            $decl->dispose();
            Heartbeat::beat();
        }
        $this->resolveReferences($world);

        return $map;
    }

    /**
     * Drop every declaration (and break the reference cycles they hold with their builder and parents).
     * Call it when the declarations are no longer needed, e.g. after a manual {@see materialize()}.
     */
    public function release(): void
    {
        foreach ($this->declarations as $decl) {
            $decl->dispose();
        }
        $this->declarations = [];
    }

    /**
     * @param array<string, int> $map
     */
    private function materializeDeclaration(
        EntityDeclaration $decl,
        World $world,
        ?int $parentId,
        array &$map,
    ): int {
        $entity = $world->createEntity();
        $id = $entity->id;
        $map[$decl->getName()] = $id;

        $document = $decl->getDocument();
        if ($document !== null) {
            $this->documentIds[$document][] = [$decl->getSourceId(), $id];
        }
        foreach ($decl->getPrefabDocuments() as [$prefabDocument, $sourceId]) {
            $this->documentIds[$prefabDocument][] = [$sourceId, $id];
        }

        // Auto-attach NameTag
        $hasNameTag = false;
        foreach ($decl->getComponents() as $component) {
            if ($component instanceof NameTag) {
                $hasNameTag = true;
            }
            $clone = clone $component;
            $entity->attach($clone);
            $componentDocument = $decl->documentOf($component);
            if ($componentDocument !== null && EntityReferences::properties($clone::class) !== []) {
                $this->documentComponents[] = [$componentDocument, $clone, $decl->getName()];
            }
        }
        if (!$hasNameTag) {
            $entity->attach(new NameTag($decl->getName()));
        }

        // Wire up parent/child links on whichever transform component exists. With documents in
        // play that waits until their ids are resolved, or live and document ids would mix.
        if ($parentId !== null) {
            if ($this->documentCount === 0) {
                $this->link($world, $parentId, $id);
            } else {
                $this->pendingLinks[] = [$parentId, $id];
            }
        }

        // Materialize children
        foreach ($decl->getChildren() as $childDecl) {
            $this->materializeDeclaration($childDecl, $world, $id, $map);
        }

        return $id;
    }

    private function link(World $world, int $parentId, int $id): void
    {
        $transform2D = $world->tryGetComponent($id, Transform2D::class);
        if ($transform2D instanceof Transform2D) {
            $transform2D->parentEntityId = $parentId;
        }
        $parentTransform2D = $world->tryGetComponent($parentId, Transform2D::class);
        if ($parentTransform2D instanceof Transform2D) {
            $parentTransform2D->childEntityIds[] = $id;
        }

        $transform3D = $world->tryGetComponent($id, Transform3D::class);
        if ($transform3D instanceof Transform3D) {
            $transform3D->parentEntityId = $parentId;
        }
        $parentTransform3D = $world->tryGetComponent($parentId, Transform3D::class);
        if ($parentTransform3D instanceof Transform3D) {
            $parentTransform3D->childEntityIds[] = $id;
        }
    }

    /**
     * A document may list a child in `childEntityIds` and nest it as well.
     *
     * @param list<int> $parentIds
     */
    private function dedupeChildren(World $world, array $parentIds): void
    {
        foreach ($parentIds as $id) {
            $transform2D = $world->tryGetComponent($id, Transform2D::class);
            if ($transform2D instanceof Transform2D) {
                $transform2D->childEntityIds = array_values(array_unique($transform2D->childEntityIds));
            }
            $transform3D = $world->tryGetComponent($id, Transform3D::class);
            if ($transform3D instanceof Transform3D) {
                $transform3D->childEntityIds = array_values(array_unique($transform3D->childEntityIds));
            }
        }
    }

    private function resetReferences(): void
    {
        $this->documentComponents = [];
        $this->documentIds = [];
        $this->pendingLinks = [];
        $this->unresolved = [];
    }

    private function resolveReferences(World $world): void
    {
        $maps = array_map(EntityReferences::idMap(...), $this->documentIds);
        foreach ($this->documentComponents as [$document, $component, $name]) {
            array_push($this->unresolved, ...EntityReferences::remap($component, $maps[$document] ?? [], $name));
        }
        $parents = [];
        foreach ($this->pendingLinks as [$parentId, $id]) {
            $this->link($world, $parentId, $id);
            $parents[$parentId] = true;
        }
        $this->dedupeChildren($world, array_keys($parents));
        $this->documentComponents = $this->documentIds = $this->pendingLinks = [];
        EntityReferences::report($this->unresolved);
    }
}
