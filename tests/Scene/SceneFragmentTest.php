<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Scene;

use PHPUnit\Framework\TestCase;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\AbstractComponent;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MeshData;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Geometry\PackedMeshData;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Scene\SceneBuilder;
use PHPolygon\Scene\SceneFragment;
use PHPolygon\Thread\ParallelCapability;

final class SceneFragmentTest extends TestCase
{
    protected function setUp(): void
    {
        MeshRegistry::clear();
        MaterialRegistry::clear();
    }

    protected function tearDown(): void
    {
        MeshRegistry::clear();
        MaterialRegistry::clear();
    }

    public function testDeclarationsArriveAsBuilt(): void
    {
        $build = static function (SceneBuilder $b): void {
            $b->entity('root')
                ->with(new Transform3D(position: new Vec3(1.0, 2.0, 3.0)))
                ->tag('a', 'b')
                ->persist()
                ->child('leaf')
                ->with(new MeshRenderer('box', 'red'));
            $b->entity('second');
        };
        $direct = new SceneBuilder();
        $build($direct);

        $target = new SceneBuilder();
        $target->entity('before');
        SceneFragment::apply(SceneFragment::capture($build), $target);

        $declarations = $target->getDeclarations();
        self::assertSame(['before', 'root', 'second'], array_map(static fn ($d) => $d->getName(), $declarations));
        $root = $declarations[1];
        $expected = $direct->getDeclarations()[0];
        self::assertEquals($expected->getComponents(), $root->getComponents());
        self::assertSame(['a', 'b'], $root->getTags());
        self::assertTrue($root->isPersistent());
        self::assertSame('leaf', $root->getChildren()[0]->getName());
        self::assertEquals($expected->getChildren()[0]->getComponents(), $root->getChildren()[0]->getComponents());
    }

    public function testAdoptedDeclarationsBelongToTheTargetBuilder(): void
    {
        $target = new SceneBuilder();
        SceneFragment::apply(SceneFragment::capture(static function (SceneBuilder $b): void {
            $b->entity('root')->child('leaf');
        }), $target);

        $target->getDeclarations()[0]->getChildren()[0]->entity('added');

        self::assertSame(['root', 'added'], array_map(static fn ($d) => $d->getName(), $target->getDeclarations()));
    }

    public function testDocumentsOfSeveralFragmentsStayApart(): void
    {
        $fragment = SceneFragment::capture(static function (SceneBuilder $b): void {
            $b->beginDocument();
            $b->entity('in-document')->sourceId(1);
            $b->endDocument();
        });

        $target = new SceneBuilder();
        SceneFragment::apply($fragment, $target);
        SceneFragment::apply($fragment, $target);
        $target->beginDocument();
        $target->entity('own');
        $target->endDocument();

        self::assertSame([1, 2, 3], array_map(static fn ($d) => $d->getDocument(), $target->getDeclarations()));
    }

    public function testRegistrationsMadeWhileBuildingTravelAlong(): void
    {
        MeshRegistry::register('kept', BoxMesh::generate(1.0, 1.0, 1.0));
        MaterialRegistry::register('kept', new Material());

        $fragment = SceneFragment::capture(static function (): void {
            MeshRegistry::register('new', new MeshData([0.1, 0.2, 0.3], [0.0, 1.0, 0.0], [0.5, 0.5], [0]));
            MeshRegistry::registerPacked('packed', PackedMeshData::fromMeshData(BoxMesh::generate(2.0, 1.0, 1.0)));
            MaterialRegistry::register('paint', new Material(albedo: new Color(0.25, 0.5, 0.75)));
        });
        MeshRegistry::clear();
        MaterialRegistry::clear();
        SceneFragment::apply($fragment, new SceneBuilder());

        self::assertFalse(MeshRegistry::has('kept'));
        self::assertFalse(MaterialRegistry::has('kept'));
        self::assertNotNull(MeshRegistry::packed('packed'));
        self::assertSame([0.1, 0.2, 0.3], MeshRegistry::get('new')?->vertices);
        self::assertSame([0], MeshRegistry::get('new')?->indices);
        self::assertNull(MeshRegistry::get('new')?->tangents);
        self::assertEquals(new Color(0.25, 0.5, 0.75), MaterialRegistry::get('paint')?->albedo);
    }

    public function testWhatIsAlreadyThereAndEqualIsLeftAlone(): void
    {
        $fragment = SceneFragment::capture(static function (): void {
            MeshRegistry::register('shared', BoxMesh::generate(1.0, 1.0, 1.0));
            MaterialRegistry::register('shared', new Material());
        });
        $mesh = MeshRegistry::get('shared');
        $material = MaterialRegistry::get('shared');

        SceneFragment::apply($fragment, new SceneBuilder());

        self::assertSame($mesh, MeshRegistry::get('shared'));
        self::assertSame($material, MaterialRegistry::get('shared'));
    }

    public function testAValueThatCannotCrossIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);

        SceneFragment::capture(static function (SceneBuilder $b): void {
            $b->entity('bound')->with(new ClosureHolder(static fn (): int => 1));
        });
    }

    public function testALazyMeshRegisteredWhileBuildingIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);

        SceneFragment::capture(static function (): void {
            MeshRegistry::registerLazy('later', static fn (): MeshData => BoxMesh::generate(1.0, 1.0, 1.0));
        });
    }

    public function testAFragmentBuiltInAThreadOutlivesIt(): void
    {
        $bootstrap = ParallelCapability::autoloadBootstrap();
        if (!ParallelCapability::isAvailable() || $bootstrap === null) {
            self::markTestSkipped('ext-parallel is not available.');
        }
        $runtime = new \parallel\Runtime($bootstrap);
        $future = $runtime->run(static fn (): string => \PHPolygon\Scene\SceneFragment::capture(
            static function (\PHPolygon\Scene\SceneBuilder $b): void {
                $b->entity('from-a-thread')->with(new \PHPolygon\Component\MeshRenderer('box', 'red'));
                \PHPolygon\Rendering\MaterialRegistry::register('thread-paint', new \PHPolygon\Rendering\Material());
            },
        ));
        $fragment = $future?->value();
        $runtime->close();
        self::assertIsString($fragment);

        $target = new SceneBuilder();
        SceneFragment::apply($fragment, $target);

        $declaration = $target->getDeclarations()[0];
        self::assertSame('from-a-thread', $declaration->getName());
        $renderer = $declaration->getComponents()[0];
        self::assertInstanceOf(MeshRenderer::class, $renderer);
        self::assertSame('red', $renderer->materialId);
        self::assertTrue(MaterialRegistry::has('thread-paint'));
    }
}

final class ClosureHolder extends AbstractComponent
{
    public function __construct(public ?\Closure $callback = null) {}
}
