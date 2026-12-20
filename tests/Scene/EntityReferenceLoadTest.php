<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Scene;

use PHPolygon\Component\NameTag;
use PHPolygon\Component\PosePlayer;
use PHPolygon\Component\SignalTrack;
use PHPolygon\Component\SkinnedMeshRenderer;
use PHPolygon\Component\SquadMember;
use PHPolygon\Component\Transform3D;
use PHPolygon\Component\TransportRun;
use PHPolygon\ECS\EntityReferences;
use PHPolygon\ECS\World;
use PHPolygon\Scene\PrefabRegistry;
use PHPolygon\Scene\Scene;
use PHPolygon\Scene\SceneBuilder;
use PHPolygon\Scene\Transpiler\JsonSceneLoader;
use PHPolygon\Scene\Transpiler\PrefabExporter;
use PHPolygon\Scene\Transpiler\PrefabInstantiator;
use PHPolygon\Scene\Transpiler\SceneTranspiler;
use PHPolygon\Scene\Transpiler\WorldExporter;
use PHPolygon\Scene\Transpiler\WorldImporter;
use PHPUnit\Framework\TestCase;

/** Entity references point at the same entity after every way of loading. */
class EntityReferenceLoadTest extends TestCase
{
    /** A figure whose skin, pose bindings and squad leader are other entities. */
    private function world(): World
    {
        $world = new World();
        $skin = $world->createEntity();
        $rig = $world->createEntity();
        $arm = $world->createEntity();

        $skinTf = new Transform3D();
        $rigTf = new Transform3D();
        $armTf = new Transform3D();
        $skin->attach($skinTf)->attach(new NameTag('Figure'))->attach(new SkinnedMeshRenderer(poseEntityId: $rig->id));
        $rig->attach($rigTf)->attach(new NameTag('Rig'))->attach(new PosePlayer('biped', ['arm' => $arm->id]));
        $arm->attach($armTf)->attach(new NameTag('Arm'))->attach(new SquadMember($skin->id));
        $skinTf->addChild($rigTf, $rig->id, $skin->id);
        $rigTf->addChild($armTf, $arm->id, $rig->id);

        return $world;
    }

    /** @param array<string, int> $ids name => entity id */
    private function assertFigure(World $world, array $ids): void
    {
        self::assertSame($ids['Rig'], $world->getComponent($ids['Figure'], SkinnedMeshRenderer::class)->poseEntityId);
        self::assertSame(['arm' => $ids['Arm']], $world->getComponent($ids['Rig'], PosePlayer::class)->bindings);
        self::assertSame($ids['Figure'], $world->getComponent($ids['Arm'], SquadMember::class)->leaderId);
        self::assertSame([$ids['Rig']], $world->getComponent($ids['Figure'], Transform3D::class)->childEntityIds);
        self::assertSame($ids['Figure'], $world->getComponent($ids['Rig'], Transform3D::class)->parentEntityId);
        self::assertSame([$ids['Arm']], $world->getComponent($ids['Rig'], Transform3D::class)->childEntityIds);
    }

    /** A world whose ids differ from the source's: every stale id would hit a bystander. */
    private function occupiedWorld(): World
    {
        $world = new World();
        for ($i = 0; $i < 5; $i++) {
            $world->createEntity();
        }

        return $world;
    }

    /** @return array<string, int> */
    private function byName(World $world): array
    {
        $ids = [];
        foreach ($world->aliveEntityIds() as $id) {
            $tag = $world->tryGetComponent($id, NameTag::class);
            if ($tag !== null) {
                $ids[$tag->name] = $id;
            }
        }

        return $ids;
    }

    /** @return array<string, mixed> */
    private function snapshot(): array
    {
        /** @var array<string, mixed> */
        return json_decode((new WorldExporter())->toJson($this->world()), true);
    }

    public function testWorldImport(): void
    {
        $world = $this->occupiedWorld();
        $importer = new WorldImporter();
        $ids = $importer->apply($world, $this->snapshot());

        $this->assertFigure($world, $ids);
        self::assertSame([], $importer->unresolvedReferences());
    }

    public function testPrefabRoundTrip(): void
    {
        $exporter = new PrefabExporter();
        /** @var array<string, mixed> $document */
        $document = json_decode((string) json_encode($exporter->export($this->world(), 1)), true);
        self::assertSame([], $exporter->unresolvedReferences());

        $world = $this->occupiedWorld();
        $instantiator = new PrefabInstantiator();
        $instantiator->instantiate($world, $document, 'a_');
        $instantiator->instantiate($world, $document, 'b_');

        $ids = $this->byName($world);
        foreach (['a_', 'b_'] as $copy) {
            $this->assertFigure($world, ['Figure' => $ids["{$copy}Figure"], 'Rig' => $ids["{$copy}Rig"], 'Arm' => $ids["{$copy}Arm"]]);
        }
        self::assertSame([], $instantiator->unresolvedReferences());
    }

    public function testPrefabWithoutReferencesCarriesNoIds(): void
    {
        $world = new World();
        $world->createEntity()->attach(new Transform3D());

        self::assertArrayNotHasKey('id', (new PrefabExporter())->export($world, 1)['root']);
    }

    public function testPrefabExportReportsAReferenceLeavingTheSubtree(): void
    {
        $world = $this->world();
        $exporter = new PrefabExporter();
        $document = $exporter->export($world, 2); // the rig; the arm's leader is above it

        self::assertCount(1, $exporter->unresolvedReferences());
        self::assertSame(1, $exporter->unresolvedReferences()[0]->reference);
        self::assertSame(1, $world->getComponent(3, SquadMember::class)->leaderId, 'the live component is untouched');

        $target = $this->occupiedWorld();
        (new PrefabInstantiator())->instantiate($target, $document);
        self::assertSame(0, $target->getComponent($this->byName($target)['Arm'], SquadMember::class)->leaderId);
    }

    public function testPrefabWrittenWithoutIdsReportsStaleReferences(): void
    {
        $world = $this->occupiedWorld();
        $instantiator = new PrefabInstantiator();
        $instantiator->instantiate($world, ['name' => 'old', 'root' => [
            'name' => 'Figure',
            'components' => [['_class' => SkinnedMeshRenderer::class, 'poseEntityId' => 2]],
        ]]);

        self::assertNull($world->getComponent($this->byName($world)['Figure'], SkinnedMeshRenderer::class)->poseEntityId);
        self::assertCount(1, $instantiator->unresolvedReferences());
    }

    public function testOldUnnamedEntitiesResolveByTheirExportedName(): void
    {
        $world = $this->occupiedWorld();
        $ids = (new WorldImporter())->apply($world, ['entities' => [
            ['name' => 'entity_7', 'components' => [['_class' => SquadMember::class, 'leaderId' => 9]]],
            ['name' => 'entity_9', 'components' => []],
        ]]);

        self::assertSame($ids['entity_9'], $world->getComponent($ids['entity_7'], SquadMember::class)->leaderId);
    }

    public function testListsDropOrZeroWhatIsMissing(): void
    {
        $track = new SignalTrack(items: [4, 5, 6]);
        $run = new TransportRun();
        $run->items = [4, 5, 6];

        self::assertCount(1, EntityReferences::remap($track, [4 => 40, 6 => 60], 't'));
        self::assertSame([40, 60], $track->items);
        self::assertCount(1, EntityReferences::remap($run, [4 => 40, 6 => 60], 't'));
        self::assertSame([40, 0, 60], $run->items);
    }

    public function testAnIdTwoEntitiesClaimIsReported(): void
    {
        $importer = new WorldImporter();
        $world = new World();
        $ids = $importer->apply($world, ['entities' => [
            ['id' => 3, 'name' => 'a', 'components' => []],
            ['id' => 3, 'name' => 'b', 'components' => []],
            ['id' => 4, 'name' => 'c', 'components' => [['_class' => SquadMember::class, 'leaderId' => 3]]],
        ]]);

        self::assertSame(0, $world->getComponent($ids['c'], SquadMember::class)->leaderId);
        self::assertCount(1, $importer->unresolvedReferences());
    }

    public function testJsonSceneLoaderResolvesPerDocumentAndLeavesCodeAlone(): void
    {
        $builder = new SceneBuilder();
        $builder->entity('ByCode')->with(new SquadMember(2)); // a live id, not a document's
        $loader = new JsonSceneLoader();
        $loader->load($builder, $this->snapshot(), new PrefabRegistry());

        $world = $this->occupiedWorld();
        $ids = $builder->materialize($world);

        $this->assertFigure($world, $ids);
        self::assertSame(2, $world->getComponent($ids['ByCode'], SquadMember::class)->leaderId);
        self::assertSame([], $builder->unresolvedReferences());
    }

    public function testTwoDocumentsMayUseTheSameIds(): void
    {
        $builder = new SceneBuilder();
        foreach (['a', 'b'] as $copy) {
            $builder->beginDocument();
            $builder->entity("{$copy}1")->sourceId(1)->with(new Transform3D())
                ->child("{$copy}2")->sourceId(2)->with(new Transform3D())->with(new SquadMember(1));
            $builder->endDocument();
        }
        $world = $this->occupiedWorld();
        $ids = $builder->materializeAndRelease($world);

        foreach (['a', 'b'] as $copy) {
            self::assertSame($ids["{$copy}1"], $world->getComponent($ids["{$copy}2"], SquadMember::class)->leaderId);
            self::assertSame([$ids["{$copy}2"]], $world->getComponent($ids["{$copy}1"], Transform3D::class)->childEntityIds);
        }
    }

    public function testGeneratedPhpScene(): void
    {
        $data = $this->snapshot();
        $data['_scene'] = 'PHPolygonTestRefs\\Figure' . bin2hex(random_bytes(4));
        $transpiler = new SceneTranspiler();

        $code = $transpiler->fromArray($data);
        $scene = $this->load($code, $data['_scene']);

        $builder = new SceneBuilder();
        $scene->build($builder);
        $world = $this->occupiedWorld();
        $this->assertFigure($world, $builder->materialize($world));
        self::assertSame([], $builder->unresolvedReferences());

        // PHP -> JSON -> PHP keeps the ids the references name.
        $again = $transpiler->fromArray($transpiler->toArray($scene));
        self::assertSame(strstr($code, 'function build('), strstr($again, 'function build('));
    }

    public function testSceneWithoutReferencesIsGeneratedAsBefore(): void
    {
        $code = (new SceneTranspiler())->fromArray([
            'name' => 'plain',
            'entities' => [['id' => 1, 'name' => 'a', 'components' => [['_class' => Transform3D::class]]]],
        ]);

        self::assertStringNotContainsString('Document', $code);
        self::assertStringNotContainsString('sourceId', $code);
    }

    public function testTranspilingTwoDocumentsRenumbersCollidingIds(): void
    {
        $scene = new class () extends Scene {
            public function getName(): string
            {
                return 'two';
            }

            public function build(SceneBuilder $builder): void
            {
                foreach (['a', 'b'] as $copy) {
                    $builder->beginDocument();
                    $builder->entity("{$copy}1")->sourceId(1);
                    $builder->entity("{$copy}2")->sourceId(2)->with(new SquadMember(1));
                    $builder->endDocument();
                }
            }
        };

        $world = new World();
        $ids = (new WorldImporter())->apply($world, (new SceneTranspiler())->toArray($scene));

        self::assertSame($ids['a1'], $world->getComponent($ids['a2'], SquadMember::class)->leaderId);
        self::assertSame($ids['b1'], $world->getComponent($ids['b2'], SquadMember::class)->leaderId);
    }

    private function load(string $code, string $class): Scene
    {
        $file = tempnam(sys_get_temp_dir(), 'refs');
        file_put_contents($file, $code);
        try {
            require $file;
        } finally {
            unlink($file);
        }
        $scene = new $class();
        self::assertInstanceOf(Scene::class, $scene);

        return $scene;
    }
}
