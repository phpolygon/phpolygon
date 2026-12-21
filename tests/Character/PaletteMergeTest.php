<?php

declare(strict_types=1);

namespace PHPolygon\Tests\Character;

use PHPolygon\Character\FigureMerger;
use PHPolygon\Character\FigurePart;
use PHPolygon\Character\HumanoidKit;
use PHPolygon\Character\HumanoidLayout;
use PHPolygon\Character\PaletteBinding;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\World;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\DrawMesh;
use PHPolygon\Rendering\Command\DrawMeshInstanced;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\NullRenderer3D;
use PHPolygon\Rendering\PaletteEntry;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\Rendering\SurfacePalette;
use PHPolygon\Scene\SceneBuilder;
use PHPolygon\System\Renderer3DSystem;
use PHPolygon\System\Transform3DSystem;
use PHPUnit\Framework\TestCase;

final class PaletteMergeTest extends TestCase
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
        $kit = new HumanoidKit();
        foreach ($kit->ids() as $n => $id) {
            MeshRegistry::register($id, BoxMesh::generate(0.1 + 0.01 * $n, 0.2, 0.3));
        }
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
    }

    private static function layout(): HumanoidLayout
    {
        return new HumanoidLayout(new HumanoidKit());
    }

    private static function binding(bool $unifyShadows = true): PaletteBinding
    {
        return new PaletteBinding(SurfacePalette::fromMaterials(array_values(array_unique(array_values(self::MATERIALS)))), 'fig_palette', $unifyShadows);
    }

    /** Recorded on main before the palette existed: the default output must stay byte for byte what it was. */
    public function testWithoutAPaletteTheMergeIsUnchanged(): void
    {
        $ids = [];
        foreach (self::layout()->merged(self::MATERIALS)->groups as $g) {
            $ids[] = $g->meshId . ' ' . $g->materialId . ' ' . (int) $g->castShadows;
        }
        self::assertSame([
            'char_fig_56ccff40fdbc8aa2 m_shirt 1',
            'char_fig_1a7d72f1616a4cf1 m_pants 1',
            'char_fig_fee84b83951d2956 m_skin 1',
            'char_fig_0e058cd880f35d3b m_hair 1',
            'char_fig_781b7f1dfb843ae0 m_eye 0',
            'char_fig_4b636f89d36d5d62 m_pupil 0',
            'char_fig_0ab65030a418c6e0 m_glint 0',
            'char_fig_e47f485550122075 m_hair 0',
            'char_fig_3480e7b5330c2432 m_skin 0',
            'char_fig_55ec16c2f87a4839 m_mouth 0',
            'char_fig_700a4cf70a21bd46 m_shoe 1',
        ], $ids);
    }

    public function testAPaletteFusesEveryMaterialIntoOneMesh(): void
    {
        $layout = self::layout();
        $flat = $layout->parts(self::MATERIALS);
        $plain = $layout->merged(self::MATERIALS);
        $figure = $layout->merged(self::MATERIALS, palette: self::binding());

        self::assertCount(1, $figure->groups);
        self::assertGreaterThan(1, count($plain->groups));
        self::assertSame('fig_palette', $figure->groups[0]->materialId);
        self::assertTrue($figure->groups[0]->castShadows, 'a group casts when any of its parts does');
        self::assertSame($plain->triangleCount(), $figure->triangleCount());
        self::assertCount(count($flat), $figure->groups[0]->parts);
        self::assertSame($plain->partNames(), $figure->partNames(), 'sockets are untouched');
    }

    public function testEveryPartCarriesItsEntrysUv(): void
    {
        $binding = self::binding();
        $figure = self::layout()->merged(self::MATERIALS, palette: $binding);
        $mesh = $figure->groups[0]->mesh();

        $found = [];
        for ($i = 0; $i < $mesh->vertexCount(); $i++) {
            $found[round($mesh->uvs[$i * 2], 4) . ',' . round($mesh->uvs[$i * 2 + 1], 4)] = true;
        }
        $want = [];
        foreach (array_unique(array_values(self::MATERIALS)) as $id) {
            [$u, $v] = $binding->palette->uv($id);
            $want[round($u, 4) . ',' . round($v, 4)] = true;
        }
        self::assertEqualsCanonicalizing(array_keys($want), array_keys($found));
    }

    public function testShadowFlagsStaySeparateUnlessUnified(): void
    {
        $split = self::layout()->merged(self::MATERIALS, palette: self::binding(false));
        self::assertCount(2, $split->groups);
        $flags = array_map(static fn ($g): bool => $g->castShadows, $split->groups);
        sort($flags);
        self::assertSame([false, true], $flags);
        self::assertNotSame($split->groups[0]->meshId, $split->groups[1]->meshId);
    }

    public function testAMaterialOutsideThePaletteKeepsItsOwnGroup(): void
    {
        $palette = SurfacePalette::fromMaterials(['m_shirt', 'm_pants', 'm_skin', 'm_hair', 'm_shoe']);
        $figure = self::layout()->merged(self::MATERIALS, palette: new PaletteBinding($palette, 'fig_palette', true));
        $materials = array_map(static fn ($g): string => $g->materialId, $figure->groups);
        self::assertContains('fig_palette', $materials);
        self::assertContains('m_eye', $materials);
        self::assertContains('m_mouth', $materials);
        self::assertNotContains('m_skin', $materials);
    }

    public function testTheWorkerPathGivesTheSameBytes(): void
    {
        $request = self::layout()->mergeRequest(self::MATERIALS, palette: self::binding());
        $payload = $request->payload();
        self::assertSame($payload, unserialize(serialize($payload)), 'plain data survives a thread hand-over');
        self::assertIsArray($payload['placements'][0][3] ?? null);
        self::assertSame(FigureMerger::merge($payload), FigureMerger::job($payload, \PHPolygon\Thread\WorkerCache::instance()));
        self::assertSame($request->run()->groups[0]->meshId, $request->finish(FigureMerger::merge($payload))->groups[0]->meshId);
    }

    public function testAFigureIsOneEntityAndOneDraw(): void
    {
        $layout = self::layout();
        $flatParts = count($layout->parts(self::MATERIALS));
        $plain = $layout->merged(self::MATERIALS)->register();
        $single = $layout->merged(self::MATERIALS, palette: self::binding())->register();
        MaterialRegistry::register('fig_palette', self::binding()->palette->material('fig_palette', false));

        $measure = static function (\PHPolygon\Character\MergedFigure $figure, int $figures): array {
            $builder = new SceneBuilder();
            for ($i = 0; $i < $figures; $i++) {
                $root = $builder->entity("F{$i}")->with(new Transform3D(position: new Vec3($i * 2.0, 0.0, 0.0)));
                foreach ($figure->groups as $g => $group) {
                    $root->child("F{$i}_G{$g}")->with(new Transform3D())
                        ->with(new MeshRenderer(meshId: $group->meshId, materialId: $group->materialId, castShadows: $group->castShadows, batchable: false));
                }
            }
            $world = new World();
            $map = $builder->materialize($world);
            $spy = new class extends NullRenderer3D {
                public int $draws = 0;

                public function render(RenderCommandList $commandList): void
                {
                    $this->draws = count($commandList->ofType(DrawMesh::class)) + count($commandList->ofType(DrawMeshInstanced::class));
                }
            };
            $world->addSystem(new Transform3DSystem());
            $world->addSystem(new Renderer3DSystem($spy, new RenderCommandList()));
            $world->update(1.0 / 60.0);
            $world->render();

            return [count($map) - $figures, $spy->draws];
        };

        [$plainEntities, $plainDraws] = $measure($plain, 5);
        [$singleEntities, $singleDraws] = $measure($single, 5);
        fwrite(STDERR, "\nfigure of {$flatParts} parts, 5 figures: merged per material {$plainEntities} entities / {$plainDraws} draws; palette {$singleEntities} entities / {$singleDraws} draws\n");
        self::assertSame(5, $singleEntities);
        self::assertSame(5, $singleDraws);
        self::assertSame(count($plain->groups) * 5, $plainEntities);
    }
}
