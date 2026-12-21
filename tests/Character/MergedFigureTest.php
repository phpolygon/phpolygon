<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Character;

use PHPolygon\Character\FigureMerger;
use PHPolygon\Character\FigurePart;
use PHPolygon\Character\HumanoidKit;
use PHPolygon\Character\HumanoidLayout;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MeshData;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Mat4;
use PHPolygon\Thread\AsyncJobPool;
use PHPolygon\Thread\ParallelCapability;
use PHPUnit\Framework\TestCase;

final class MergedFigureTest extends TestCase
{
    private const array MATERIALS = [
        FigurePart::CHEST => 'm_shirt', FigurePart::SHIRT => 'm_shirt', FigurePart::PANTS => 'm_pants',
        FigurePart::SKIN => 'm_skin', FigurePart::HAIR => 'm_hair', FigurePart::SHOE => 'm_shoe',
        FigurePart::EYE_WHITE => 'm_eye', FigurePart::PUPIL => 'm_pupil', FigurePart::GLINT => 'm_glint',
        FigurePart::MOUTH => 'm_mouth',
    ];

    protected function setUp(): void
    {
        MeshRegistry::clear();
        // One distinct box per kit part keeps the merge tests quick and the geometry checkable.
        $kit = new HumanoidKit();
        foreach ($kit->ids() as $n => $id) {
            MeshRegistry::register($id, BoxMesh::generate(0.1 + 0.01 * $n, 0.2, 0.3));
        }
    }

    protected function tearDown(): void
    {
        MeshRegistry::clear();
    }

    private static function layout(): HumanoidLayout
    {
        return new HumanoidLayout(new HumanoidKit());
    }

    public function testOneMeshPerMaterialHoldsEveryPartOnce(): void
    {
        $layout = self::layout();
        $flat = $layout->parts(self::MATERIALS);
        $figure = $layout->merged(self::MATERIALS);

        $byMaterial = [];
        foreach ($flat as $p) {
            $byMaterial[$p->materialId][] = $p->name;
        }
        // Brows (hair material) and the face parts (no shadow) never share a mesh with a shadow caster of their material.
        $names = [];
        foreach ($figure->groups as $g) {
            foreach ($g->parts as $n) {
                $names[] = $n;
            }
        }
        sort($names);
        $expected = array_map(static fn (FigurePart $p): string => $p->name, $flat);
        sort($expected);
        self::assertSame($expected, $names);
        self::assertLessThan(count($flat), count($figure->groups));
        self::assertSame(
            array_sum(array_map(static fn (FigurePart $p): int => MeshRegistry::get($p->meshId)->triangleCount(), $flat)),
            $figure->triangleCount(),
        );
        foreach ($figure->groups as $g) {
            self::assertContains($g->materialId, array_keys($byMaterial));
        }
    }

    public function testPartsAreMovedByTheirLayoutTransform(): void
    {
        $layout = self::layout();
        $figure = $layout->merged([FigurePart::SKIN => 'm_skin']);
        $skin = $figure->groups[0];
        $mesh = $skin->mesh();

        // Expected bounds: the union of the placed boxes of the skin parts.
        $min = [INF, INF, INF];
        $max = [-INF, -INF, -INF];
        foreach ($layout->parts([FigurePart::SKIN => 'm_skin']) as $p) {
            $placed = MeshRegistry::get($p->meshId)->transformed(Mat4::trs($p->position, $p->rotation, $p->scale));
            for ($i = 0, $n = count($placed->vertices); $i < $n; $i += 3) {
                for ($k = 0; $k < 3; $k++) {
                    $min[$k] = min($min[$k], $placed->vertices[$i + $k]);
                    $max[$k] = max($max[$k], $placed->vertices[$i + $k]);
                }
            }
        }
        $b = $mesh->bounds();
        foreach ([0 => 'x', 1 => 'y', 2 => 'z'] as $k => $axis) {
            self::assertEqualsWithDelta($min[$k], $b['min']->{$axis}, 1e-4, "min {$axis}");
            self::assertEqualsWithDelta($max[$k], $b['max']->{$axis}, 1e-4, "max {$axis}");
        }
    }

    public function testRolesWithoutMaterialAndTheGroundPartStayOut(): void
    {
        $ground = new FigurePart('Shadow', \PHPolygon\Math\Vec3::zero(), \PHPolygon\Math\Quaternion::identity(), new \PHPolygon\Math\Vec3(1.0, 1.0, 1.0), 'disc', FigurePart::GROUND);
        MeshRegistry::register('disc', BoxMesh::generate(1.0, 0.01, 1.0));
        $layout = new HumanoidLayout(new HumanoidKit(), $ground);
        $figure = $layout->merged(self::MATERIALS + [FigurePart::GROUND => 'm_shadow']);

        self::assertFalse($figure->has('Shadow'));
        self::assertFalse($figure->has('Cap'), 'no hat material, no cap');
        self::assertTrue($figure->has('Head'));
        foreach ($figure->groups as $g) {
            self::assertNotSame('m_shadow', $g->materialId);
        }
    }

    public function testRolesSharingAMaterialShareAMesh(): void
    {
        $one = array_fill_keys(array_keys(self::MATERIALS), 'm_all');
        $figure = self::layout()->merged($one);

        // Only the shadow flag splits: casters in one mesh, the six face parts in the other.
        self::assertCount(2, $figure->groups);
        $casters = array_values(array_filter($figure->groups, static fn ($g): bool => $g->castShadows));
        $face = array_values(array_filter($figure->groups, static fn ($g): bool => !$g->castShadows));
        self::assertSame(['Eyes', 'Pupils', 'Glints', 'Brows', 'Nose', 'Mouth'], $face[0]->parts);
        self::assertNotContains('Head', $face[0]->parts);
        self::assertContains('Head', $casters[0]->parts);
    }

    public function testAnchorsAreTheRestFramesOfTheLayout(): void
    {
        $layout = self::layout();
        $figure = $layout->merged(self::MATERIALS, 0.2, 0.5);
        foreach ($layout->parts(self::MATERIALS, 0.2, 0.5) as $p) {
            $a = $figure->anchor($p->name);
            self::assertSame($p->position->x, $a->position->x, $p->name);
            self::assertSame($p->position->y, $a->position->y, $p->name);
            self::assertSame($p->rotation->w, $a->rotation->w, $p->name);
        }
        $this->expectException(\OutOfBoundsException::class);
        $figure->anchor('Cap');
    }

    public function testMeshIdsFollowTheGeometryAndRegistrationIsIdempotent(): void
    {
        $layout = self::layout();
        $a = $layout->merged(self::MATERIALS);
        $b = $layout->merged(self::MATERIALS);
        $posed = $layout->merged(self::MATERIALS, 0.6);

        self::assertSame(array_map(static fn ($g): string => $g->meshId, $a->groups), array_map(static fn ($g): string => $g->meshId, $b->groups));
        $arm = static fn ($f): string => $f->groups[array_search('m_shirt', array_map(static fn ($g): string => $g->materialId, $f->groups), true)]->meshId;
        self::assertNotSame($arm($a), $arm($posed), 'another arm pose is another mesh');
        self::assertStringStartsWith('char_fig_', $a->groups[0]->meshId);

        $a->register();
        $first = MeshRegistry::get($a->groups[0]->meshId);
        $b->register();
        self::assertSame($first, MeshRegistry::get($a->groups[0]->meshId), 'a second registration keeps the mesh');
    }

    public function testMergingNeedsNeitherTheRegistryNorTheKit(): void
    {
        $request = self::layout()->mergeRequest(self::MATERIALS);
        $payload = $request->payload();
        MeshRegistry::clear();

        $packed = FigureMerger::merge($payload);

        self::assertCount($payload['groups'], $packed);
        self::assertSame($request->finish($packed)->triangleCount(), $request->finish(FigureMerger::merge($payload))->triangleCount());
        $this->assertPlain($payload);
    }

    /** @param mixed $value */
    private function assertPlain(mixed $value): void
    {
        if (is_array($value)) {
            foreach ($value as $v) {
                $this->assertPlain($v);
            }

            return;
        }
        self::assertTrue(is_scalar($value), 'payload holds only scalars, strings and arrays: ' . get_debug_type($value));
    }

    public function testResultsAreTheSameForAnyNumberOfWorkers(): void
    {
        $request = self::layout()->mergeRequest(self::MATERIALS);
        $inline = FigureMerger::merge($request->payload());

        $results = [];
        foreach ([0, 2] as $workers) {
            if ($workers > 0 && !ParallelCapability::isAvailable()) {
                continue;
            }
            $pool = new AsyncJobPool($workers, '512M', 60.0, 1);
            $pool->register('figure', FigureMerger::class . '::job');
            foreach ([0, 1] as $i) {
                $pool->submit("fig{$i}", 0, 0, 'figure', $request->payload());
            }
            $deadline = hrtime(true) + 60_000_000_000;
            $done = [];
            while (count($done) < 2 && hrtime(true) < $deadline) {
                foreach ($pool->collect() as $r) {
                    self::assertTrue($r->isOk(), (string) $r->error);
                    $done[] = $r->value;
                }
                usleep(1000);
            }
            self::assertCount(2, $done, "workers={$workers}");
            $pool->shutdown();
            $results[$workers] = $done;
        }

        foreach ($results as $workers => $done) {
            foreach ($done as $value) {
                self::assertSame($inline, $value, "workers={$workers} differs from the calling thread");
            }
        }
        if (!ParallelCapability::isAvailable()) {
            self::markTestIncomplete('ext-parallel (ZTS) not available: only the inline pool ran');
        }
    }

    public function testTheRequestFinishesIntoTheSameFigureAsRun(): void
    {
        $request = self::layout()->mergeRequest(self::MATERIALS);
        $viaJob = $request->finish(FigureMerger::job($request->payload(), \PHPolygon\Thread\WorkerCache::instance()));
        $direct = $request->run();

        self::assertSame(
            array_map(static fn ($g): string => $g->meshId . $g->materialId, $direct->groups),
            array_map(static fn ($g): string => $g->meshId . $g->materialId, $viaJob->groups),
        );
        self::assertInstanceOf(MeshData::class, $direct->groups[0]->mesh());
    }
}
