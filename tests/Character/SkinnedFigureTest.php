<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Character;

use PHPolygon\Animation\Pose;
use PHPolygon\Animation\PoseDocument;
use PHPolygon\Animation\PoseLibrary;
use PHPolygon\Character\FigureMerger;
use PHPolygon\Character\FigurePart;
use PHPolygon\Character\FigureSkin;
use PHPolygon\Character\HumanoidDetail;
use PHPolygon\Character\HumanoidGait;
use PHPolygon\Character\HumanoidKit;
use PHPolygon\Character\HumanoidLayout;
use PHPolygon\Character\HumanoidMotion;
use PHPolygon\Character\HumanoidRig;
use PHPolygon\Character\HumanoidSpec;
use PHPolygon\Character\MergedFigure;
use PHPolygon\Character\PaletteBinding;
use PHPolygon\Component\PosePlayer;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MeshData;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Geometry\SkinnedMeshData;
use PHPolygon\Geometry\SkinnedMeshRegistry;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\DrawSkinnedMesh;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\SurfacePalette;
use PHPolygon\System\PosePlayerSystem;
use PHPolygon\System\SkinnedMeshRendererSystem;
use PHPolygon\System\Transform3DSystem;
use PHPolygon\Thread\WorkerCache;
use PHPUnit\Framework\TestCase;

/**
 * The skinned output of the character kit: one weighted mesh per material (or one for the whole figure with a
 * palette), the rig, its motion and the one-entity draw. The kit meshes are boxes of a distinct size per part: the
 * checks are about weights, frames and bytes, not about the look of a hand.
 */
final class SkinnedFigureTest extends TestCase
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
        MaterialRegistry::clear();
        SkinnedMeshRegistry::clear();
        PoseLibrary::clear();
        $i = 0;
        foreach (array_unique(array_values(self::MATERIALS)) as $id) {
            MaterialRegistry::register($id, new Material(albedo: new Color(0.1 + 0.07 * $i, 0.3, 0.5), roughness: 0.3 + 0.05 * $i));
            $i++;
        }
    }

    protected function tearDown(): void
    {
        MeshRegistry::clear();
        MaterialRegistry::clear();
        SkinnedMeshRegistry::clear();
        PoseLibrary::clear();
        putenv('PHPOLYGON_NO_CULL');
    }

    /** A kit whose meshes are registered boxes, one size per part (the default kit takes seconds to build). */
    private static function boxed(?HumanoidSpec $spec = null): HumanoidLayout
    {
        $kit = new HumanoidKit($spec ?? new HumanoidSpec());
        foreach ($kit->ids() as $n => $id) {
            MeshRegistry::register($id, BoxMesh::generate(0.1 + 0.01 * $n, 0.2, 0.3));
        }

        return new HumanoidLayout($kit);
    }

    /** A kit that generates boxes and registers nothing: for the registry-free path. */
    private static function boxKit(?HumanoidSpec $spec = null): HumanoidKit
    {
        $kit = new HumanoidKit($spec ?? new HumanoidSpec());
        foreach ($kit->parts() as $n => $part) {
            if (!str_ends_with($part, '_l')) {
                $kit = $kit->withPart($part, static fn (HumanoidSpec $s): MeshData => BoxMesh::generate(0.1 + 0.01 * $n, 0.2, 0.3));
            }
        }

        return $kit;
    }

    private static function binding(): PaletteBinding
    {
        return new PaletteBinding(SurfacePalette::fromMaterials(array_values(array_unique(array_values(self::MATERIALS)))), 'fig_palette', true);
    }

    /** Recorded on main before this feature: the unskinned merge must stay byte for byte what it was. */
    public function testTheUnskinnedMergeIsUnchanged(): void
    {
        $expected = [
            'default' => ['char_fig_a403f246d21e19a7', 'char_fig_8d344ffb76e37aeb', 'char_fig_56ccff40fdbc8aa2 char_fig_1a7d72f1616a4cf1 char_fig_fee84b83951d2956 char_fig_0e058cd880f35d3b char_fig_781b7f1dfb843ae0 char_fig_4b636f89d36d5d62 char_fig_0ab65030a418c6e0 char_fig_e47f485550122075 char_fig_3480e7b5330c2432 char_fig_55ec16c2f87a4839 char_fig_700a4cf70a21bd46'],
            'naked' => ['char_nude_fig_9a42ac851cb9256e', 'char_nude_fig_4f2554319bb85b95', 'char_nude_fig_6e1c3b304145ecd0 char_nude_fig_0e058cd880f35d3b char_nude_fig_781b7f1dfb843ae0 char_nude_fig_4b636f89d36d5d62 char_nude_fig_0ab65030a418c6e0 char_nude_fig_e47f485550122075 char_nude_fig_3480e7b5330c2432 char_nude_fig_55ec16c2f87a4839'],
            'low' => ['char_d50_200_0_fig_5ad1e55e1a72666a', 'char_d50_200_0_fig_c73b7d6c2e6ab99f', 'char_d50_200_0_fig_56ccff40fdbc8aa2 char_d50_200_0_fig_1a7d72f1616a4cf1 char_d50_200_0_fig_fee84b83951d2956 char_d50_200_0_fig_0e058cd880f35d3b char_d50_200_0_fig_700a4cf70a21bd46'],
        ];
        $specs = ['default' => new HumanoidSpec(), 'naked' => (new HumanoidSpec())->asNaked(), 'low' => (new HumanoidSpec())->withDetail(HumanoidDetail::low())];
        foreach ($specs as $name => $spec) {
            MeshRegistry::clear();
            $layout = self::boxed($spec);
            $palette = $layout->merged(self::MATERIALS, palette: self::binding())->groups[0]->meshId;
            $pitched = $layout->merged(self::MATERIALS, 0.5, 0.4, self::binding())->groups[0]->meshId;
            $plain = implode(' ', array_map(static fn ($g): string => $g->meshId, $layout->merged(self::MATERIALS)->groups));
            self::assertSame($expected[$name], [$palette, $pitched, $plain], $name);
        }
    }

    public function testTheRigIsTheSameForEveryLook(): void
    {
        $default = HumanoidRig::forSpec(new HumanoidSpec());
        foreach ([(new HumanoidSpec())->asNaked(), (new HumanoidSpec())->withDetail(HumanoidDetail::low())] as $spec) {
            $rig = HumanoidRig::forSpec($spec);
            self::assertSame($default->jointNames(), $rig->jointNames());
            self::assertSame(SkinnedMeshData::restInverseBind($default), SkinnedMeshData::restInverseBind($rig));
        }
        self::assertCount(17, $default->jointNames());
        $names = $default->jointNames();
        self::assertSame($names, array_values(array_unique($names)));
    }

    public function testTheRigRestPoseIsTheLayoutsRestPose(): void
    {
        $spec = new HumanoidSpec();
        $layout = self::boxed($spec);
        $rig = HumanoidRig::forSpec($spec);
        $solved = $rig->solve(new Pose());
        $d = $spec->body;
        $frames = [];
        foreach ($layout->geometry() as $p) {
            $frames[$p->name] = $p;
        }
        // The joint of each limb part sits at the part's origin and turns like the part.
        $pivots = ['Arm' => 'shoulder', 'Forearm' => 'elbow', 'Leg' => 'hip', 'Shin' => 'knee'];
        foreach ([0, 1] as $i) {
            $side = $i === 0 ? -1 : 1;
            foreach ($pivots as $part => $joint) {
                [$pos, $rot] = $solved[HumanoidRig::side($joint, $side)];
                $f = $frames["{$part}_{$i}"];
                self::assertLessThan(1e-9, $pos->sub($f->position)->length(), "{$part}_{$i} position");
                self::assertTrue($rot->equals($f->rotation, 1e-9), "{$part}_{$i} rotation");
            }
            [$wp, $wr] = $solved[HumanoidRig::side('wrist', $side)];
            $hand = $frames["Hand_{$i}"];
            self::assertLessThan(1e-9, $wp->add($wr->rotateVec3(new Vec3(0.0, -$d->handDrop(), 0.0)))->sub($hand->position)->length(), "Hand_{$i}");
            [$ap, $ar] = $solved[HumanoidRig::side('ankle', $side)];
            $foot = $frames["Foot_{$i}"];
            self::assertLessThan(1e-9, $ap->add($ar->rotateVec3(new Vec3(0.0, -$d->footDrop(), $d->footForward)))->sub($foot->position)->length(), "Foot_{$i}");
        }
        self::assertLessThan(1e-9, $solved['chest'][0]->sub($frames['Torso']->position)->length());
        self::assertLessThan(1e-9, $solved['pelvis'][0]->sub($frames['Hip']->position)->length());
        self::assertLessThan(1e-9, $solved['head'][0]->y - $d->neckY, 'the head turns about the neck pivot the facing system uses');
    }

    public function testEveryPartIsRiggedAndTheWeightsSumToOne(): void
    {
        $layout = self::boxed();
        foreach ($layout->parts(self::MATERIALS) as $part) {
            $w = HumanoidRig::influences($part->name);
            self::assertNotNull($w, $part->name);
            self::assertEqualsWithDelta(1.0, array_sum($w), 1e-12, $part->name);
            self::assertContains(array_key_first($w), HumanoidRig::forSpec(new HumanoidSpec())->jointNames());
        }
        self::assertNull(HumanoidRig::influences('Backpack'));
        self::assertSame(['chest' => 1.0], HumanoidRig::influences('Deltoid_0'), 'the shoulder cap stays on the chest');
        self::assertSame('wrist_l', HumanoidRig::jointOf('Hand_1'), 'index 1 is the figure\'s left (+X)');
    }

    /** @return array<string, array{0: bool, 1: HumanoidSpec}> */
    public static function lookProvider(): array
    {
        return [
            'plain' => [false, new HumanoidSpec()],
            'palette' => [true, new HumanoidSpec()],
            'naked palette' => [true, (new HumanoidSpec())->asNaked()],
            'low palette' => [true, (new HumanoidSpec())->withDetail(HumanoidDetail::low())],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('lookProvider')]
    public function testTheSkinnedMeshIsTheUnskinnedMeshWithWeights(bool $withPalette, HumanoidSpec $spec): void
    {
        $palette = $withPalette ? self::binding() : null;
        $layout = self::boxed($spec);
        $plain = $layout->merged(self::MATERIALS, palette: $palette);
        $skinned = $layout->merged(self::MATERIALS, palette: $palette, skinned: true);

        self::assertTrue($skinned->isSkinned());
        self::assertFalse($plain->isSkinned());
        self::assertCount(count($plain->groups), $skinned->groups);
        $skin = $skinned->skin();
        self::assertNotNull($skin);
        foreach ($plain->groups as $g => $group) {
            $s = $skinned->groups[$g];
            self::assertSame($group->packed, $s->packed, 'the same mesh bytes');
            self::assertSame($group->parts, $s->parts);
            self::assertSame($group->materialId, $s->materialId);
            self::assertNotSame($group->meshId, $s->meshId, 'a skinned mesh has an id of its own');
            self::assertStringContainsString('_skin_', $s->meshId);

            $packed = $s->skinnedMesh($skin);
            $n = $packed->vertexCount();
            $data = $packed->toSkinnedMeshData();
            $jointCount = count($skin->jointNames);
            for ($v = 0; $v < $n; $v++) {
                $sum = 0.0;
                for ($k = 0; $k < 4; $k++) {
                    $w = $data->weights[$v * 4 + $k];
                    $sum += $w;
                    self::assertLessThan($jointCount, $data->joints[$v * 4 + $k]);
                    self::assertGreaterThanOrEqual(0.0, $w);
                }
                self::assertEqualsWithDelta(1.0, $sum, 1e-6, "vertex {$v} of group {$g} is fully bound");
                self::assertGreaterThan(0.0, $data->weights[$v * 4], "vertex {$v}: the heaviest influence comes first");
            }
        }
        self::assertSame($plain->vertexCount(), $skinned->vertexCount());
    }

    /** The bind pose solved through the rig is the identity: skinning at rest gives back the unskinned vertices. */
    public function testTheRestPaletteGivesTheUnskinnedMesh(): void
    {
        $spec = new HumanoidSpec();
        $layout = self::boxed($spec);
        $rig = HumanoidRig::forSpec($spec);
        $figure = $layout->merged(self::MATERIALS, palette: self::binding(), skinned: true);
        $skin = $figure->skin();
        self::assertNotNull($skin);
        $data = $figure->groups[0]->skinnedMesh($skin)->toSkinnedMeshData();
        $posed = $data->skin($data->palette($rig, [[], null]));
        self::assertLessThan(1e-5, self::maxDiff($posed->vertices, $data->mesh->vertices));
        self::assertLessThan(1e-5, self::maxDiff($posed->normals, $data->mesh->normals));
    }

    /**
     * Every limb part of a skinned figure lands where the flat-part walker would place it, for the stick gait and for
     * the planted one: the rig carries the gait over without a residue; the rest of the body stays put.
     *
     * @return array<string, array{0: bool}>
     */
    public static function gaitProvider(): array
    {
        return ['stick' => [false], 'planted' => [true]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('gaitProvider')]
    public function testAWalkingSkinnedFigureMatchesTheFlatParts(bool $planted): void
    {
        $spec = new HumanoidSpec();
        $layout = self::boxed($spec);
        $rig = HumanoidRig::forSpec($spec);
        $gait = new HumanoidGait($spec, $planted);
        $figure = $layout->merged(self::MATERIALS, palette: self::binding(), skinned: true);
        $skin = $figure->skin();
        self::assertNotNull($skin);
        $data = $figure->groups[0]->skinnedMesh($skin)->toSkinnedMeshData();
        $meshOf = [];
        foreach ($layout->parts(self::MATERIALS) as $part) {
            $meshOf[$part->name] = $part->meshId;
        }
        $limbs = [];
        foreach ([0, 1] as $i) {
            foreach (['Leg', 'Shin', 'Foot', 'Arm', 'Forearm', 'Hand'] as $p) {
                $limbs[] = "{$p}_{$i}";
            }
        }

        foreach ([0.3, 1.1, 2.0, 2.9, 4.4, 5.7] as $phase) {
            $move = 1.0;
            $pose = HumanoidMotion::walkPose($spec, $rig, $gait, $phase, $move);
            $skinned = $data->skin($data->palette($rig, $pose->raw()));
            $flat = $gait->pose($phase, $move);
            $lift = $gait->rootLift($phase, $move);
            $offset = 0;
            $worst = 0.0;
            $moved = [];
            foreach ($figure->groups[0]->parts as $name) {
                $source = MeshRegistry::get($meshOf[$name]);
                self::assertNotNull($source);
                $count = $source->vertexCount();
                if (in_array($name, $limbs, true)) {
                    $m = Mat4::trs($flat[$name][0], $flat[$name][1], Vec3::one());
                    $expected = [];
                    for ($v = 0; $v < $count; $v++) {
                        $p = $m->transformPoint(new Vec3($source->vertices[$v * 3], $source->vertices[$v * 3 + 1], $source->vertices[$v * 3 + 2]));
                        array_push($expected, $p->x, $p->y + $lift, $p->z);
                    }
                    $worst = max($worst, self::maxDiff(array_slice($skinned->vertices, ($offset) * 3, $count * 3), $expected));
                    $moved[$name] = true;
                }
                $offset += $count;
            }
            self::assertLessThan(2e-4, $worst, "phase {$phase}, " . ($planted ? 'planted' : 'stick') . ': worst vertex distance from the flat part');
            self::assertCount(12, $moved);
        }
    }

    public function testThePartsOutsideTheLimbsStayAtRestInAWalk(): void
    {
        $spec = new HumanoidSpec();
        $layout = self::boxed($spec);
        $rig = HumanoidRig::forSpec($spec);
        $figure = $layout->merged(self::MATERIALS, palette: self::binding(), skinned: true);
        $skin = $figure->skin();
        self::assertNotNull($skin);
        $data = $figure->groups[0]->skinnedMesh($skin)->toSkinnedMeshData();
        $pose = HumanoidMotion::walkPose($spec, $rig, new HumanoidGait($spec), 1.3);
        $skinned = $data->skin($data->palette($rig, $pose->raw()));
        $meshOf = [];
        foreach ($layout->parts(self::MATERIALS) as $part) {
            $meshOf[$part->name] = MeshRegistry::get($part->meshId)?->vertexCount() ?? 0;
        }
        $offset = 0;
        $checked = [];
        foreach ($figure->groups[0]->parts as $name) {
            $count = $meshOf[$name];
            $rest = array_slice($data->mesh->vertices, $offset * 3, $count * 3);
            $now = array_slice($skinned->vertices, $offset * 3, $count * 3);
            if (in_array($name, ['Hip', 'Torso', 'Neck', 'Head', 'Hair', 'Deltoid_0', 'Deltoid_1'], true)) {
                self::assertLessThan(1e-5, self::maxDiff($rest, $now), "{$name} stays");
                $checked[] = $name;
            }
            if ($name === 'Foot_0' || $name === 'Hand_1') {
                self::assertGreaterThan(0.01, self::maxDiff($rest, $now), "{$name} moves");
                $checked[] = $name;
            }
            $offset += $count;
        }
        self::assertCount(9, $checked);
    }

    public function testASkinnedFigureNeedsTheRestPose(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::boxed()->merged(self::MATERIALS, 0.3, null, null, true);
    }

    public function testTheWorkerPathGivesTheSameBytesWithoutARegistry(): void
    {
        $layout = self::boxed();
        $request = $layout->mergeRequest(self::MATERIALS, palette: self::binding(), skinned: true);
        $payload = $request->payload();
        self::assertSame($payload, unserialize(serialize($payload)), 'plain data survives a thread hand-over');
        self::assertArrayHasKey('skin', $payload);
        $inline = FigureMerger::mergeSkinned($payload);

        // The merge reads no registry: with every registry empty a worker gets the same bytes.
        MeshRegistry::clear();
        SkinnedMeshRegistry::clear();
        self::assertSame($inline, FigureMerger::job($payload, WorkerCache::instance()));
        self::assertSame($inline, FigureMerger::mergeSkinned(unserialize(serialize($payload))));
        $viaWorker = $request->finish(FigureMerger::job($payload, WorkerCache::instance()));
        self::assertSame($request->run()->groups[0]->meshId, $viaWorker->groups[0]->meshId);

        // An unskinned payload keeps its old shape: plain packed strings, no skin key.
        $plain = self::boxed()->mergeRequest(self::MATERIALS, palette: self::binding())->payload();
        self::assertArrayNotHasKey('skin', $plain);
        self::assertIsString(FigureMerger::job($plain, WorkerCache::instance())[0]);
    }

    /**
     * Real worker threads, not the calling thread: a skinned payload merges to the same bytes on 0 and 2 workers, and a
     * worker that builds the request itself from packed meshes gives the same bytes and registers no kit mesh.
     */
    public function testSkinnedBytesAreTheSameOnWorkerThreads(): void
    {
        $layout = self::boxed();
        $materials = self::MATERIALS;
        $payload = $layout->mergeRequest($materials, skinned: true)->payload();
        $expected = FigureMerger::mergeSkinned($payload);
        $packed = [];
        foreach ($layout->kit->ids() as $n => $id) {
            $mesh = MeshRegistry::get($id);
            self::assertNotNull($mesh);
            $packed[$id] = \PHPolygon\Geometry\PackedMeshData::fromMeshData($mesh->withoutUnusedTail())->pack();
        }
        MeshRegistry::clear();   // from here on the registry holds nothing the workers could lean on

        $ran = [];
        foreach ([0, 2] as $workers) {
            if ($workers > 0 && !\PHPolygon\Thread\ParallelCapability::isAvailable()) {
                continue;
            }
            $pool = new \PHPolygon\Thread\AsyncJobPool($workers, '512M', 60.0, 1);
            $pool->register('merge', FigureMerger::class . '::job');
            $pool->register('build', FigureRequestJob::class . '::run');
            $pool->submit('a', 0, 0, 'merge', $payload);
            $pool->submit('b', 0, 0, 'build', ['packed' => $packed, 'materials' => $materials, 'skinned' => true]);
            $pool->submit('c', 0, 0, 'build', ['packed' => $packed, 'materials' => $materials, 'skinned' => false]);
            $done = [];
            $deadline = hrtime(true) + 90_000_000_000;
            while (count($done) < 3 && hrtime(true) < $deadline) {
                foreach ($pool->collect() as $r) {
                    self::assertTrue($r->isOk(), (string) $r->error);
                    $done[$r->key] = $r->value;
                }
                usleep(1000);
            }
            $pool->shutdown();
            self::assertCount(3, $done, "workers={$workers}");
            self::assertSame($expected, $done['a'], "workers={$workers}: the skinned merge differs from the calling thread");
            self::assertSame($expected, $done['b']['result'], "workers={$workers}: building the request on the worker differs");
            self::assertSame(0, $done['b']['registered'], 'the worker registered a kit mesh');
            self::assertSame(array_map(static fn (array $g): string => $g[0], $expected), $done['c']['result'], 'the unskinned answer is the same meshes');
            $ran[] = $workers;
        }
        if (!\PHPolygon\Thread\ParallelCapability::isAvailable()) {
            self::markTestIncomplete('ext-parallel (ZTS) not available: only the inline pool ran');
        }
        self::assertSame([0, 2], $ran);
    }

    public function testARequestFromPackedMeshesNeverTouchesTheRegistry(): void
    {
        $kit = self::boxKit();
        $layout = new HumanoidLayout($kit);
        $packed = $kit->packedMeshes();
        self::assertFalse(MeshRegistry::has($kit->meshId('torso')), 'packing registers nothing');

        $payloads = [];
        foreach ([false, true] as $skinned) {
            $payloads[(int) $skinned] = $layout->mergeRequestPacked(self::MATERIALS, $packed, palette: self::binding(), skinned: $skinned)->payload();
            self::assertFalse(MeshRegistry::has($kit->meshId('torso')), 'building the request registers nothing');
            self::assertFalse(MeshRegistry::has($kit->meshId('hand_r')));
        }
        // The registry path (which registers the kit meshes) gives the same payload, bit for bit.
        foreach ([false, true] as $skinned) {
            $registered = $layout->mergeRequest(self::MATERIALS, palette: self::binding(), skinned: $skinned);
            self::assertSame($registered->payload(), $payloads[(int) $skinned]);
        }
    }

    public function testAFigureIsOneEntityAndOneCommandWithAPalette(): void
    {
        $spec = new HumanoidSpec();
        $layout = self::boxed($spec);
        PoseDocument::fromJson(HumanoidMotion::document($spec)->toJson())->register();
        $palette = $layout->merged(self::MATERIALS, palette: self::binding(), skinned: true)->register();
        $plain = $layout->merged(self::MATERIALS, skinned: true)->register();
        self::assertSame(1, count($palette->groups));
        self::assertGreaterThan(1, count($plain->groups));

        foreach ([[$palette, 1], [$plain, count($plain->groups)]] as [$figure, $commands]) {
            [$entities, $draws, $stats] = $this->drawFigures($figure, 5, 'humanoid/walk');
            self::assertSame(5, $entities, 'one entity per figure, whatever the number of materials');
            self::assertCount($commands, $draws, 'one instanced command per mesh');
            foreach ($draws as $d) {
                self::assertCount(5, $d->models);
            }
            self::assertSame(1, $stats['palettes'], 'five figures in one pose share one palette');
            self::assertSame(1, $stats['solved']);
        }
    }

    public function testFiguresInDifferentPosesGetTheirOwnPalette(): void
    {
        $spec = new HumanoidSpec();
        $layout = self::boxed($spec);
        HumanoidMotion::document($spec)->register();
        $figure = $layout->merged(self::MATERIALS, palette: self::binding(), skinned: true)->register();
        [$entities, $draws, $stats] = $this->drawFigures($figure, 4, 'humanoid/walk', 0.11);
        self::assertSame(4, $entities);
        self::assertSame(4, $stats['palettes']);
        self::assertCount(1, $draws);
        self::assertSame(4, count($draws[0]->palettes));
    }

    /**
     * @return array{0: int, 1: list<DrawSkinnedMesh>, 2: array<string, int>}
     */
    private function drawFigures(MergedFigure $figure, int $count, string $clip, float $staggerSeconds = 0.0): array
    {
        $world = new World();
        $list = new RenderCommandList();
        $world->addSystem(new PosePlayerSystem());
        $world->addSystem(new Transform3DSystem());
        $system = new SkinnedMeshRendererSystem($list);
        $world->addSystem($system);
        $entities = 0;
        for ($i = 0; $i < $count; $i++) {
            $e = $world->createEntity();
            $e->attach(new Transform3D(position: new Vec3($i * 1.0 - 2.0, 0.0, -6.0)));
            $e->attach($figure->skinnedRenderer());
            $player = new PosePlayer('humanoid', [], $clip);
            $player->time = $i * $staggerSeconds;
            $e->attach($player);
            $entities++;
        }
        $world->update(0.05);
        $list->clear();
        $list->add(new SetCamera(Mat4::lookAt(new Vec3(0.0, 1.5, 0.0), new Vec3(0.0, 1.0, -6.0), new Vec3(0.0, 1.0, 0.0)), Mat4::perspective(deg2rad(60.0), 1.0, 0.1, 500.0)));
        $world->render();
        $draws = [];
        foreach ($list->getCommands() as $cmd) {
            if ($cmd instanceof DrawSkinnedMesh) {
                $draws[] = $cmd;
            }
        }

        return [$entities, $draws, $system->stats()];
    }

    public function testAnAnchorFollowsItsJoint(): void
    {
        $spec = new HumanoidSpec();
        $layout = self::boxed($spec);
        $rig = HumanoidRig::forSpec($spec);
        $figure = $layout->merged(self::MATERIALS, palette: self::binding(), skinned: true);
        $gait = new HumanoidGait($spec, true);

        // At rest the joint anchor reproduces the part's rest frame.
        foreach (['Hand_0', 'Hand_1', 'Head', 'Foot_1', 'Forearm_0'] as $part) {
            $joint = HumanoidRig::jointOf($part);
            self::assertNotNull($joint);
            $rest = HumanoidRig::jointMatrix($rig, [[], null], $joint)->multiply($figure->jointAnchor($rig, $part));
            $frame = $figure->anchor($part);
            self::assertLessThan(1e-9, $rest->getTranslation()->sub($frame->position)->length(), $part);
        }

        // Under a gait pose the hand's anchor is where the flat-part walker puts the hand.
        foreach ([0.7, 2.4, 5.0] as $phase) {
            $pose = HumanoidMotion::walkPose($spec, $rig, $gait, $phase);
            $flat = $gait->pose($phase, 1.0);
            foreach ([0, 1] as $i) {
                $part = "Hand_{$i}";
                $m = HumanoidRig::jointMatrix($rig, $pose->raw(), (string) HumanoidRig::jointOf($part))->multiply($figure->jointAnchor($rig, $part));
                $expected = $flat[$part][0];
                $expected = new Vec3($expected->x, $expected->y + $gait->rootLift($phase, 1.0), $expected->z);
                self::assertLessThan(1e-4, $m->getTranslation()->sub($expected)->length(), "{$part} at {$phase}");
                $rot = Quaternion::fromRotationMatrix($m);
                self::assertGreaterThan(1.0 - 1e-6, abs($rot->dot($flat[$part][1])), "{$part} rotation at {$phase}");
            }
        }

        // The grip anchor is the hand's centre, the point the aim pose puts on its grip.
        $d = $spec->body;
        $aim = HumanoidMotion::aimPose($spec, $rig, 0.0, new Vec3(-0.08, -0.06, 0.40), new Vec3(0.04, -0.07, 0.55));
        $grip = HumanoidRig::anchorMatrix($spec, $rig, $aim->raw(), 'hand_grip_r')->getTranslation();
        self::assertLessThan(1e-5, $grip->sub(new Vec3(-0.08, $d->shoulderY - 0.06, 0.40))->length());
        $left = HumanoidRig::anchorMatrix($spec, $rig, $aim->raw(), 'hand_grip_l')->getTranslation();
        self::assertLessThan(1e-5, $left->sub(new Vec3(0.04, $d->shoulderY - 0.07, 0.55))->length());
    }

    public function testTheAimPoseRaisesTheHandsWithThePitch(): void
    {
        $spec = new HumanoidSpec();
        $rig = HumanoidRig::forSpec($spec);
        $level = HumanoidRig::anchorMatrix($spec, $rig, HumanoidMotion::aimPose($spec, $rig, 0.0)->raw(), 'hand_grip_r')->getTranslation();
        $up = HumanoidRig::anchorMatrix($spec, $rig, HumanoidMotion::aimPose($spec, $rig, 0.6)->raw(), 'hand_grip_r')->getTranslation();
        $down = HumanoidRig::anchorMatrix($spec, $rig, HumanoidMotion::aimPose($spec, $rig, -0.6)->raw(), 'hand_grip_r')->getTranslation();
        self::assertGreaterThan($level->y + 0.1, $up->y);
        self::assertLessThan($level->y - 0.1, $down->y);
        $pivot = new Vec3(0.0, $spec->body->shoulderY, 0.0);
        self::assertEqualsWithDelta($up->sub($pivot)->length(), $level->sub($pivot)->length(), 1e-5, 'pitching keeps the grip at its distance from the shoulder line');

        // The aim sets arms and head only; layered over a walk the legs and the pelvis are the walk's.
        $walk = HumanoidMotion::walkPose($spec, $rig, new HumanoidGait($spec, true), 2.0)->raw();
        $mixed = HumanoidRig::layer($walk, HumanoidMotion::aimPose($spec, $rig, 0.4)->raw());
        foreach (HumanoidRig::LEGS as $joint) {
            self::assertSame($walk[0][$joint] ?? null, $mixed[0][$joint] ?? null, $joint);
        }
        self::assertSame($walk[1], $mixed[1], 'the pelvis dip stays');
        self::assertNotSame($walk[0]['shoulder_r'], $mixed[0]['shoulder_r']);
        // The pitch clamps instead of folding the arm through the body.
        self::assertEquals(HumanoidMotion::aimPose($spec, $rig, 9.0)->raw(), HumanoidMotion::aimPose($spec, $rig, HumanoidMotion::AIM_MAX_PITCH)->raw());
    }

    /** The documented way to aim while walking: the player walks, the game layers the aim on its rawPose and sets the palette. */
    public function testAimOverAWalkingPlayerKeepsTheLegsOfTheWalk(): void
    {
        $spec = new HumanoidSpec();
        $layout = self::boxed($spec);
        $rig = HumanoidRig::forSpec($spec);
        HumanoidMotion::document($spec)->register();
        $figure = $layout->merged(self::MATERIALS, palette: self::binding(), skinned: true)->register();
        $skin = $figure->skin();
        self::assertNotNull($skin);

        $world = new World();
        $list = new RenderCommandList();
        $world->addSystem(new PosePlayerSystem());
        $world->addSystem(new Transform3DSystem());
        $system = new SkinnedMeshRendererSystem($list);
        $world->addSystem($system);
        $e = $world->createEntity();
        $e->attach(new Transform3D(position: new Vec3(0.0, 0.0, -6.0)));
        $renderer = $figure->skinnedRenderer();
        $e->attach($renderer);
        $player = new PosePlayer('humanoid', [], 'humanoid/walk');
        $e->attach($player);

        $draw = static function () use ($world, $list): DrawSkinnedMesh {
            $list->clear();
            $list->add(new SetCamera(Mat4::lookAt(new Vec3(0.0, 1.5, 0.0), new Vec3(0.0, 1.0, -6.0), new Vec3(0.0, 1.0, 0.0)), Mat4::perspective(deg2rad(60.0), 1.0, 0.1, 500.0)));
            $world->render();
            $cmds = $list->ofType(DrawSkinnedMesh::class);
            self::assertCount(1, $cmds);

            return $cmds[0];
        };
        $world->update(0.37);
        $walkOnly = $draw()->palettes[0];

        $aim = HumanoidMotion::aimPose($spec, $rig, 0.5)->raw();
        $mixed = HumanoidRig::layer($player->rawPose ?? [[], null], $aim);
        $renderer->setPalette(SkinnedMeshData::paletteFor($rig, $mixed, $skin->jointNames, $skin->inverseBind));
        $world->update(0.0);
        $withAim = $draw()->palettes[0];

        self::assertNotSame($walkOnly, $withAim);
        $same = [];
        $changed = [];
        foreach ($skin->jointNames as $j => $name) {
            $slice = static fn (string $p): string => substr($p, $j * 64, 64);
            if ($slice($walkOnly) === $slice($withAim)) {
                $same[] = $name;
            } else {
                $changed[] = $name;
            }
        }
        foreach (['pelvis', ...HumanoidRig::LEGS] as $joint) {
            self::assertContains($joint, $same, "{$joint} keeps the walk");
        }
        foreach (['shoulder_r', 'elbow_l', 'head'] as $joint) {
            self::assertContains($joint, $changed, "{$joint} takes the aim");
        }
        $renderer->setPalette(null);
        $world->update(0.0);
        self::assertSame($walkOnly, $draw()->palettes[0], 'without the game palette the player poses it again');
    }

    public function testTheHeadTopAnchorIsTheTopOfTheSkull(): void
    {
        $spec = new HumanoidSpec();
        $kit = new HumanoidKit($spec);
        $rig = HumanoidRig::forSpec($spec);
        $top = $kit->generate($kit->meshId('head'))->bounds()['max']->y + $spec->body->shoulderY + $spec->head->centerAboveShoulder;
        $m = HumanoidRig::anchorMatrix($spec, $rig, [[], null], 'head_top')->getTranslation();
        self::assertEqualsWithDelta($top, $m->y, 1e-3);
        self::assertEqualsWithDelta(0.0, $m->x, 1e-9);
        $this->expectException(\InvalidArgumentException::class);
        HumanoidRig::anchor($spec, 'nowhere');
    }

    public function testTheBaseClipsAreDataAndRoundTrip(): void
    {
        $spec = new HumanoidSpec();
        $document = HumanoidMotion::document($spec);
        $json = $document->toJson();
        $again = PoseDocument::fromJson($json);
        self::assertSame($json, $again->toJson());
        self::assertSame(['idle', 'walk', 'walk_planted', 'aim'], array_keys($again->clips));

        $again->register();
        $rig = PoseLibrary::rig('humanoid');
        self::assertNotNull($rig);
        // Saved and loaded again, every key of the walks and the aim is the pose that was baked: every joint's rotation,
        // every translation (the planted ankles) and the pelvis offset (the planted hip dip).
        foreach (['walk' => false, 'walk_planted' => true] as $name => $planted) {
            $clip = PoseLibrary::clip("humanoid/{$name}");
            self::assertNotNull($clip);
            $gait = new HumanoidGait($spec, $planted);
            for ($k = 0; $k < 24; $k++) {
                self::assertSamePose(HumanoidMotion::walkPose($spec, $rig, $gait, 2.0 * M_PI * $k / 24.0)->raw(), $clip->sampleRaw($k / 24.0), "{$name} key {$k}");
            }
            self::assertEquals($clip->sampleRaw(0.0), $clip->keys()[count($clip->keys()) - 1][1]->raw(), "{$name}: the loop closes");
        }
        $planted = PoseLibrary::clip('humanoid/walk_planted');
        self::assertNotNull($planted);
        self::assertNotNull($planted->sampleRaw(0.25)[1] ?? null, 'a planted walk dips the pelvis');
        $aim = PoseLibrary::clip('humanoid/aim');
        self::assertNotNull($aim);
        self::assertSamePose(HumanoidMotion::aimPose($spec, $rig, 0.0)->raw(), $aim->sampleRaw(0.0), 'aim');
    }

    public function testEulerDegreesRoundTrip(): void
    {
        foreach ([[0.3, -0.4, 0.2], [-1.2, 0.7, 0.0], [0.0, 0.0, 0.9], [1.0, 1.0, -1.0], [0.0, 0.5, 0.0]] as [$p, $y, $r]) {
            $q = Quaternion::fromEuler($p, $y, $r);
            [$dp, $dy, $dr] = HumanoidRig::degreesOf($q);
            $back = Quaternion::fromEuler(deg2rad($dp), deg2rad($dy), deg2rad($dr));
            self::assertGreaterThan(1.0 - 1e-9, abs($q->dot($back)), "{$p},{$y},{$r}");
        }
        $q = Quaternion::fromEuler(M_PI / 2.0, 0.4, 0.0);
        [$dp, $dy, $dr] = HumanoidRig::degreesOf($q);
        self::assertGreaterThan(1.0 - 1e-6, abs($q->dot(Quaternion::fromEuler(deg2rad($dp), deg2rad($dy), deg2rad($dr)))), 'at the gimbal pole');
    }

    public function testDetailLevelsShareASkeletonSoTheyFormLods(): void
    {
        $full = self::boxed()->merged(self::MATERIALS, palette: self::binding(), skinned: true)->register();
        $low = self::boxed((new HumanoidSpec())->withDetail(HumanoidDetail::low()))->merged(self::MATERIALS, palette: self::binding(), skinned: true)->register();
        $naked = self::boxed((new HumanoidSpec())->asNaked())->merged(self::MATERIALS, palette: self::binding(), skinned: true)->register();

        $key = SkinnedMeshRegistry::skeletonKey($full->groups[0]->meshId);
        self::assertNotNull($key);
        self::assertSame($key, SkinnedMeshRegistry::skeletonKey($low->groups[0]->meshId));
        self::assertSame($key, SkinnedMeshRegistry::skeletonKey($naked->groups[0]->meshId));
        SkinnedMeshRegistry::registerLods($full->groups[0]->meshId, [[25.0, $low->groups[0]->meshId]]);
        self::assertSame($low->groups[0]->meshId, SkinnedMeshRegistry::lodMesh($full->groups[0]->meshId, 1));
    }

    public function testTheBoundsHoldAnyPose(): void
    {
        $spec = new HumanoidSpec();
        $layout = self::boxed($spec);
        $rig = HumanoidRig::forSpec($spec);
        $figure = $layout->merged(self::MATERIALS, palette: self::binding(), skinned: true);
        $skin = $figure->skin();
        self::assertNotNull($skin);
        $data = $figure->groups[0]->skinnedMesh($skin)->toSkinnedMeshData();
        $b = $skin->bounds;
        $gait = new HumanoidGait($spec, true);
        $poses = [HumanoidMotion::aimPose($spec, $rig, 1.2)->raw(), HumanoidMotion::aimPose($spec, $rig, -1.2)->raw()];
        for ($k = 0; $k < 12; $k++) {
            $poses[] = HumanoidMotion::walkPose($spec, $rig, $gait, $k * M_PI / 6.0)->raw();
        }
        foreach ($poses as $pose) {
            $m = $data->skin($data->palette($rig, $pose));
            for ($v = 0; $v < $m->vertexCount(); $v++) {
                for ($a = 0; $a < 3; $a++) {
                    self::assertGreaterThanOrEqual($b['min'][$a], $m->vertices[$v * 3 + $a]);
                    self::assertLessThanOrEqual($b['max'][$a], $m->vertices[$v * 3 + $a]);
                }
            }
        }
    }

    /** @param list<float> $a @param list<float> $b */
    private static function maxDiff(array $a, array $b): float
    {
        self::assertSame(count($a), count($b));
        $max = 0.0;
        foreach ($a as $i => $v) {
            $max = max($max, abs($v - $b[$i]));
        }

        return $max;
    }

    /**
     * Two raw poses are the same pose: every joint's rotation (up to sign), every translation and the root offset.
     *
     * @param array{0: array<string, array<int, float>>, 1: array<int, float>|null, 2?: array<string, array<int, float>>} $expected
     * @param array{0: array<string, array<int, float>>, 1: array<int, float>|null, 2?: array<string, array<int, float>>} $actual
     */
    private static function assertSamePose(array $expected, array $actual, string $label): void
    {
        $identity = [0.0, 0.0, 0.0, 1.0];
        foreach (array_keys($expected[0] + $actual[0]) as $joint) {
            self::assertGreaterThan(1.0 - 1e-9, abs(self::dot($expected[0][$joint] ?? $identity, $actual[0][$joint] ?? $identity)), "{$label}: rotation of {$joint}");
        }
        $zero = [0.0, 0.0, 0.0];
        foreach (array_keys(($expected[2] ?? []) + ($actual[2] ?? [])) as $joint) {
            foreach ([0, 1, 2] as $a) {
                self::assertEqualsWithDelta(($expected[2][$joint] ?? $zero)[$a], ($actual[2][$joint] ?? $zero)[$a], 1e-9, "{$label}: translation of {$joint}");
            }
        }
        foreach ([0, 1, 2] as $a) {
            self::assertEqualsWithDelta(($expected[1] ?? $zero)[$a], ($actual[1] ?? $zero)[$a], 1e-9, "{$label}: root offset");
        }
    }

    /** @param array<int, float> $a @param array<int, float> $b */
    private static function dot(array $a, array $b): float
    {
        return $a[0] * $b[0] + $a[1] * $b[1] + $a[2] * $b[2] + ($a[3] ?? 1.0) * ($b[3] ?? 1.0);
    }
}
