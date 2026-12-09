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
use PHPolygon\Rendering\BatchBounds;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\DrawMeshInstanced;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\GraphicsSettings;
use PHPolygon\Rendering\InstancedBatchCuller;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\NullRenderer3D;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\System\Renderer3DSystem;

/**
 * Batchable movers share an instanced draw when the renderer writes no motion
 * vectors; everything that needs them single keeps them single.
 */
final class Renderer3DSystemMoverBatchingTest extends TestCase
{
    private RenderCommandList $list;

    /** @var \ArrayObject<int, object> what the last render() was given */
    private \ArrayObject $rendered;

    protected function setUp(): void
    {
        $this->rendered = new \ArrayObject();
        putenv('PHPOLYGON_PERF_MOVER_BATCH');
        MeshRegistry::clear();
        MaterialRegistry::clear();
        BatchBounds::clearCache();
        MeshRegistry::register('box', BoxMesh::generate(1.0, 1.0, 1.0));
        MaterialRegistry::register('a', new Material());
        MaterialRegistry::register('cloth', new Material(cloth: true));
    }

    protected function tearDown(): void
    {
        putenv('PHPOLYGON_PERF_MOVER_BATCH');
        MeshRegistry::clear();
        MaterialRegistry::clear();
        BatchBounds::clearCache();
    }

    private function renderer(bool $motionVectors): NullRenderer3D
    {
        return new class ($this->rendered, $motionVectors) extends NullRenderer3D {
            /** @param \ArrayObject<int, object> $sink */
            public function __construct(private readonly \ArrayObject $sink, private readonly bool $motionVectors)
            {
                parent::__construct();
            }

            public function writesMotionVectors(): bool
            {
                return $this->motionVectors;
            }

            public function render(RenderCommandList $commandList): void
            {
                $this->sink->exchangeArray($commandList->getCommands());
            }
        };
    }

    /**
     * Two resting and two moving boxes of one material, two frames; returns the
     * second frame's draws.
     *
     * @return array{0: list<DrawMesh>, 1: list<DrawMeshInstanced>}
     */
    private function draws(NullRenderer3D $renderer, string $material = 'a', ?GraphicsSettings $settings = null): array
    {
        $world = new World();
        $transforms = [];
        foreach ([-3.0, -1.0, 1.0, 3.0] as $x) {
            $entity = $world->createEntity();
            $transform = new Transform3D(position: new Vec3($x, 0.0, -10.0));
            $transform->worldMatrix = Mat4::translation($x, 0.0, -10.0);
            $world->attachComponent($entity->id, $transform);
            $world->attachComponent($entity->id, new MeshRenderer('box', $material, batchable: true));
            $transforms[] = $transform;
        }
        $this->list = new RenderCommandList();
        $system = new Renderer3DSystem($renderer, $this->list);
        if ($settings !== null) {
            $system->applyGraphicsSettings($settings);
        }
        $this->frame($system, $world);
        $transforms[2]->worldMatrix = Mat4::translation(1.0, 1.0, -10.0);
        $transforms[3]->worldMatrix = Mat4::translation(3.0, 1.0, -10.0);
        $this->frame($system, $world);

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

    private function frame(Renderer3DSystem $system, World $world): void
    {
        $this->list->add(new SetCamera(
            Mat4::lookAt(new Vec3(0.0, 0.0, 0.0), new Vec3(0.0, 0.0, -1.0), new Vec3(0.0, 1.0, 0.0)),
            Mat4::perspective(deg2rad(60.0), 1.0, 0.1, 500.0),
        ));
        $system->render($world);
    }

    public function testMoversShareABatchOfTheirOwnWithARealBound(): void
    {
        [$single, $instanced] = $this->draws($this->renderer(motionVectors: false));

        self::assertSame([], $single);
        self::assertCount(2, $instanced, 'resting and moving instances stay apart');
        [$resting, $moving] = $instanced;
        self::assertEqualsWithDelta(0.0, $resting->matrices[0]->getTranslation()->y, 1.0e-9);
        self::assertEqualsWithDelta(1.0, $moving->matrices[0]->getTranslation()->y, 1.0e-9);
        self::assertFalse($moving->isStatic);
        self::assertNull($moving->staticKey);
        self::assertFalse($moving->shadowStatic);
        $bounds = $moving->bounds;
        self::assertNotNull($bounds);
        self::assertEqualsWithDelta(2.0, $bounds->x, 1.0e-9);
        self::assertEqualsWithDelta(1.0, $bounds->y, 1.0e-9);
        self::assertEqualsWithDelta(-10.0, $bounds->z, 1.0e-9);
        self::assertGreaterThanOrEqual(1.0 + sqrt(0.75), $bounds->radius);
        self::assertLessThan(5.0, $bounds->radius);
    }

    public function testMotionVectorsKeepMoversSingle(): void
    {
        [$single, $instanced] = $this->draws($this->renderer(motionVectors: true));

        self::assertCount(2, $single);
        self::assertNotNull($single[0]->prevModelMatrix);
        self::assertCount(1, $instanced);
    }

    public function testRendererWithoutTheQueryKeepsMoversSingle(): void
    {
        $renderer = new class ($this->rendered) extends NullRenderer3D {
            /** @param \ArrayObject<int, object> $sink */
            public function __construct(private readonly \ArrayObject $sink)
            {
                parent::__construct();
            }

            public function render(RenderCommandList $commandList): void
            {
                $this->sink->exchangeArray($commandList->getCommands());
            }
        };

        [$single] = $this->draws($renderer);

        self::assertCount(2, $single);
    }

    public function testSwitchRestoresSingleMoversAndUnboundedBatches(): void
    {
        putenv('PHPOLYGON_PERF_MOVER_BATCH=0');

        [$single, $instanced] = $this->draws($this->renderer(motionVectors: false));

        self::assertCount(2, $single);
        self::assertCount(1, $instanced);
        self::assertTrue($instanced[0]->bounds?->isUnbounded());
    }

    public function testRayTracingKeepsMoversSingle(): void
    {
        [$single] = $this->draws(
            $this->renderer(motionVectors: false),
            settings: new GraphicsSettings(rayTracedShadows: true),
        );

        self::assertCount(2, $single);
    }

    public function testDisplacingMaterialKeepsMoversSingleAndBatchUnbounded(): void
    {
        [$single, $instanced] = $this->draws($this->renderer(motionVectors: false), 'cloth');

        self::assertCount(2, $single);
        self::assertCount(1, $instanced);
        self::assertTrue($instanced[0]->bounds?->isUnbounded());
    }

    public function testDisplacementRuleAgreesWithTheBatchCuller(): void
    {
        $culler = new InstancedBatchCuller();
        $culler->beginFrame();
        foreach (['a', 'cloth', 'unregistered'] as $material) {
            $batch = new DrawMeshInstanced('box', $material, [Mat4::identity()]);

            self::assertSame($culler->sphereOf($batch) === null, BatchBounds::materialDisplacesVertices($material), $material);
        }
    }
}
