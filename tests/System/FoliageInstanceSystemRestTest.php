<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPolygon\Component\FoliageInstances;
use PHPolygon\ECS\World;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\DrawMeshInstanced;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\Material;
use PHPolygon\Rendering\MaterialRegistry;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\System\FoliageInstanceSystem;
use PHPolygon\Vegetation\GrowthStage;
use PHPolygon\Vegetation\PlantForm;
use PHPolygon\Vegetation\PlantLibrary;
use PHPolygon\Vegetation\PlantSpec;
use PHPolygon\Vegetation\PlantVariant;
use PHPUnit\Framework\TestCase;

/**
 * A component that sees the same camera instances and the same settings sends its
 * batches again without testing its cells. The oracle runs the same seeded frame
 * sequence through a resting system and one that always builds its signature and
 * compares everything they emit.
 */
final class FoliageInstanceSystemRestTest extends TestCase
{
    protected function setUp(): void
    {
        MeshRegistry::clear();
        MaterialRegistry::clear();
        PlantLibrary::clear();
        MaterialRegistry::register('test_bark', Material::bark(Color::srgb('#6B4A32')));
        MaterialRegistry::register('test_leaf', Material::foliage(Color::srgb('#5E9E3A')));
        MaterialRegistry::register('test_bloom', new Material(albedo: Color::srgb('#E040C0')));
        PlantLibrary::register(new PlantVariant(
            id: 'test_tree',
            spec: PlantSpec::tree(PlantForm::Round, 9.0, 3.2, 4),
            woodMaterial: 'test_bark',
            leafMaterial: 'test_leaf',
            accentMaterial: 'test_bloom',
            accentGlow: new Color(2.0, 0.4, 1.6),
        ));
    }

    protected function tearDown(): void
    {
        PlantLibrary::clear();
        MeshRegistry::clear();
        MaterialRegistry::clear();
    }

    private function view(float $x, float $z, float $lookX, float $lookZ): Mat4
    {
        return Mat4::lookAt(new Vec3($x, 1.7, $z), new Vec3($x + $lookX, 1.7, $z + $lookZ), new Vec3(0.0, 1.0, 0.0));
    }

    private function projection(float $fov = 70.0): Mat4
    {
        return Mat4::perspective(deg2rad($fov), 16 / 9, 0.1, 2000.0);
    }

    public function testStillCameraRestsAndEmitsTheSameBatches(): void
    {
        $world = new World();
        $f = new FoliageInstances('test_tree');
        $world->createEntity()->attach($f);
        mt_srand(11);
        for ($i = 0; $i < 60; $i++) {
            $f->add(new Vec3(mt_rand(-150, 150), 0.0, mt_rand(-300, 40)), mt_rand() / mt_getrandmax() * 6.28);
        }

        $list = new RenderCommandList();
        $sys = new FoliageInstanceSystem($list);
        $view = $this->view(0.0, 0.0, 0.0, -1.0);
        $proj = $this->projection();

        $outputs = [];
        for ($frame = 0; $frame < 4; $frame++) {
            $list->clear();
            $list->add(new SetCamera($view, $proj));
            $sys->render($world);
            $outputs[] = [$sys->lastDrawCount, $sys->lastRestCount, $sys->lastRebuildCount, $list->ofType(DrawMeshInstanced::class)];
        }

        self::assertGreaterThan(0, $outputs[0][0]);
        self::assertSame(0, $outputs[0][1], 'the first frame builds');
        self::assertSame(1, $outputs[1][1]);
        self::assertSame(1, $outputs[3][1]);
        self::assertSame(0, $outputs[1][2], 'a resting frame rebuilds nothing');
        self::assertEquals($outputs[0][3], $outputs[1][3]);
        self::assertEquals($outputs[0][3], $outputs[3][3]);
        self::assertSame($outputs[0][0], $outputs[2][0]);
    }

    public function testRestedRunEqualsAnAlwaysRunSystemOverASeededSequence(): void
    {
        $world = new World();
        $f = new FoliageInstances('test_tree');
        $world->createEntity()->attach($f);
        $second = new FoliageInstances('test_tree');
        $world->createEntity()->attach($second);
        mt_srand(2027);
        for ($i = 0; $i < 90; $i++) {
            $f->add(new Vec3(mt_rand(-200, 200), 0.0, mt_rand(-420, 120)), mt_rand() / mt_getrandmax() * 6.28, 0.8 + (mt_rand() % 5) / 10);
        }
        for ($i = 0; $i < 20; $i++) {
            $second->add(new Vec3(mt_rand(-40, 40), 0.0, mt_rand(-60, 20)));
        }

        $listA = new RenderCommandList();
        $listB = new RenderCommandList();
        $resting = new FoliageInstanceSystem($listA);
        $always = new FoliageInstanceSystem($listB);
        $always->rest = false;

        $view = $this->view(0.0, 0.0, 0.0, -1.0);
        $proj = $this->projection();
        $restedFrames = 0;
        for ($frame = 0; $frame < 120; $frame++) {
            // What a frame does to the camera and the component, seeded.
            $roll = mt_rand(0, 99);
            if ($roll < 12) {
                // Drifts less than the rebuild distance: the batches stay, the view is new.
                $view = $this->view(0.2 * ($frame % 5), -0.1 * ($frame % 7), 0.0, -1.0);
            } elseif ($roll < 20) {
                // Turns: other cells are on screen.
                $a = mt_rand(0, 628) / 100.0;
                $view = $this->view(0.0, 0.0, sin($a), -cos($a));
            } elseif ($roll < 25) {
                // Walks far: moved past the rebuild distance.
                $view = $this->view(mt_rand(-60, 60), mt_rand(-60, 60), 0.0, -1.0);
            } elseif ($roll < 28) {
                $proj = $this->projection(40.0 + mt_rand(0, 50));
            } elseif ($roll < 31) {
                $f->add(new Vec3(mt_rand(-50, 50), 0.0, mt_rand(-80, 10)));
            } elseif ($roll < 34) {
                $f->setStage(0, GrowthStage::Sprouting);
            } elseif ($roll < 38) {
                $f->glow = mt_rand(0, 8) / 8.0;
            } elseif ($roll < 41) {
                $f->maxDistance = mt_rand(0, 1) === 1 ? 200.0 : 0.0;
            } elseif ($roll < 43) {
                $second->lod1Distance = 10.0 + mt_rand(0, 30);
            } elseif ($roll < 45) {
                $resting->cullMargin = $always->cullMargin = (float) mt_rand(0, 20);
            } elseif ($roll < 47) {
                // Equal values in new instances: no rest, the same result.
                $view = new Mat4($view->toArray());
            }
            // else: nothing changes - the frame the rest exists for.

            $listA->clear();
            $listB->clear();
            $listA->add(new SetCamera($view, $proj));
            $listB->add(new SetCamera($view, $proj));
            $resting->render($world);
            $always->render($world);
            $restedFrames += $resting->lastRestCount;

            self::assertSame($always->lastDrawCount, $resting->lastDrawCount, "draw count, frame $frame");
            self::assertEquals(
                $listB->ofType(DrawMeshInstanced::class),
                $listA->ofType(DrawMeshInstanced::class),
                "batches, frame $frame",
            );
        }
        self::assertGreaterThan(20, $restedFrames, 'the sequence rests often enough to test it');
    }

    public function testChangedSettingsLeaveRest(): void
    {
        $world = new World();
        $f = new FoliageInstances('test_tree');
        $world->createEntity()->attach($f);
        $f->add(new Vec3(0.0, 0.0, -10.0));
        $list = new RenderCommandList();
        $sys = new FoliageInstanceSystem($list);
        $view = $this->view(0.0, 0.0, 0.0, -1.0);
        $proj = $this->projection();

        $run = function () use ($sys, $list, $world, $view, $proj): int {
            $list->clear();
            $list->add(new SetCamera($view, $proj));
            $sys->render($world);
            return $sys->lastRestCount;
        };
        self::assertSame(0, $run());
        self::assertSame(1, $run());
        $f->maxDistance = 5.0;
        self::assertSame(0, $run());
        self::assertSame(1, $run());
        $sys->frustumCulling = false;
        self::assertSame(0, $run());
    }
}
