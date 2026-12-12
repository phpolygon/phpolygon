<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPUnit\Framework\TestCase;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\DrawMeshInstanced;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\NullRenderer3D;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\System\Renderer3DSystem;

/**
 * MeshRenderer::$batchable: what survives culling of one mesh + material becomes
 * one instanced draw; everything else about the draw stays as it was.
 */
final class Renderer3DSystemBatchingTest extends TestCase
{
    private NullRenderer3D $spy;

    /** @var \ArrayObject<int, object> what the last render() was given */
    private \ArrayObject $rendered;

    private RenderCommandList $list;

    private Renderer3DSystem $system;

    protected function setUp(): void
    {
        MeshRegistry::clear();
        MaterialRegistry::clear();
        MeshRegistry::register('box', BoxMesh::generate(1.0, 1.0, 1.0));
        MaterialRegistry::register('a', new Material());
        MaterialRegistry::register('b', new Material());
        MaterialRegistry::register('glass', new Material(alpha: 0.5));
        $this->rendered = new \ArrayObject();
        // A renderer with motion vectors, said explicitly: movers stay single.
        $this->spy = new class ($this->rendered) extends NullRenderer3D {
            /** @param \ArrayObject<int, object> $sink */
            public function __construct(private readonly \ArrayObject $sink)
            {
                parent::__construct();
            }

            public function writesMotionVectors(): bool
            {
                return true;
            }

            public function render(RenderCommandList $commandList): void
            {
                $this->sink->exchangeArray($commandList->getCommands());
            }
        };
        $this->list = new RenderCommandList();
        $this->system = new Renderer3DSystem($this->spy, $this->list);
    }

    protected function tearDown(): void
    {
        MeshRegistry::clear();
        MaterialRegistry::clear();
    }

    private static function add(World $world, Vec3 $position, string $material, bool $batchable = true): Transform3D
    {
        $entity = $world->createEntity();
        $transform = new Transform3D(position: $position);
        $transform->worldMatrix = Mat4::translation($position->x, $position->y, $position->z);
        $world->attachComponent($entity->id, $transform);
        $world->attachComponent($entity->id, new MeshRenderer('box', $material, castShadows: false, batchable: $batchable));

        return $transform;
    }

    /** @return array{0: list<DrawMesh>, 1: list<DrawMeshInstanced>} */
    private function frame(World $world): array
    {
        $this->list->add(new SetCamera(
            Mat4::lookAt(new Vec3(0.0, 0.0, 0.0), new Vec3(0.0, 0.0, -1.0), new Vec3(0.0, 1.0, 0.0)),
            Mat4::perspective(deg2rad(60.0), 1.0, 0.1, 500.0),
        ));
        $this->system->render($world);
        $single = [];
        $instanced = [];
        foreach ($this->rendered as $command) {
            if ($command instanceof DrawMesh) {
                $single[] = $command;
            } elseif ($command instanceof DrawMeshInstanced) {
                $instanced[] = $command;
            }
        }

        return [$single, $instanced];
    }

    public function testEqualDrawsMergeAndCastShadowsTravels(): void
    {
        $world = new World();
        self::add($world, new Vec3(-1.0, 0.0, -10.0), 'a');
        self::add($world, new Vec3(1.0, 0.0, -10.0), 'a');
        self::add($world, new Vec3(0.0, 1.0, -10.0), 'b');

        [$single, $instanced] = $this->frame($world);

        self::assertCount(1, $instanced);
        self::assertSame('a', $instanced[0]->materialId);
        self::assertCount(2, $instanced[0]->matrices);
        self::assertFalse($instanced[0]->castShadows);
        self::assertEncloses($instanced[0]);
        self::assertFalse($instanced[0]->isStatic);
        self::assertFalse($instanced[0]->shadowStatic);
        self::assertCount(1, $single);
        self::assertSame('b', $single[0]->materialId, 'a batch of one stays a plain draw');
    }

    /** The bound holds the unit box of every instance. */
    private static function assertEncloses(DrawMeshInstanced $batch): void
    {
        $bounds = $batch->bounds;
        self::assertNotNull($bounds);
        self::assertFalse($bounds->isUnbounded());
        foreach ($batch->matrices as $matrix) {
            $t = $matrix->getTranslation();
            $distance = sqrt(($t->x - $bounds->x) ** 2 + ($t->y - $bounds->y) ** 2 + ($t->z - $bounds->z) ** 2);
            self::assertLessThanOrEqual($bounds->radius + 1.0e-9, $distance + sqrt(0.75));
        }
    }

    public function testCullingStillAppliesPerEntity(): void
    {
        $world = new World();
        self::add($world, new Vec3(0.0, 0.0, -10.0), 'a');
        self::add($world, new Vec3(0.0, 0.0, 10.0), 'a');

        [$single, $instanced] = $this->frame($world);

        self::assertSame([], $instanced);
        self::assertCount(1, $single);
    }

    public function testMoverKeepsItsOwnDrawWithItsMotion(): void
    {
        $world = new World();
        self::add($world, new Vec3(-1.0, 0.0, -10.0), 'a');
        $mover = self::add($world, new Vec3(1.0, 0.0, -10.0), 'a');
        $this->frame($world);

        $old = $mover->worldMatrix;
        $mover->worldMatrix = Mat4::translation(2.0, 0.0, -10.0);
        [$single, $instanced] = $this->frame($world);

        self::assertSame([], $instanced);
        self::assertCount(2, $single);
        $moved = array_values(array_filter($single, static fn(DrawMesh $d): bool => $d->prevModelMatrix !== null));
        self::assertCount(1, $moved);
        self::assertSame($old, $moved[0]->prevModelMatrix);
    }

    public function testHiddenTransparentAndUnflaggedStaySingle(): void
    {
        $world = new World();
        self::add($world, new Vec3(-1.0, 0.0, -10.0), 'a', batchable: false);
        self::add($world, new Vec3(1.0, 0.0, -10.0), 'a', batchable: false);
        self::add($world, new Vec3(0.0, 1.0, -10.0), 'glass');
        self::add($world, new Vec3(0.0, -1.0, -10.0), 'glass');

        [$single, $instanced] = $this->frame($world);

        self::assertSame([], $instanced);
        self::assertCount(4, $single);
    }
}
