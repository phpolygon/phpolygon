<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPUnit\Framework\TestCase;
use PHPolygon\Animation\Pose;
use PHPolygon\Animation\PoseClip;
use PHPolygon\Animation\PoseLibrary;
use PHPolygon\Animation\PoseRig;
use PHPolygon\Component\DirectionalLight;
use PHPolygon\Component\PosePlayer;
use PHPolygon\Component\SkinnedMeshRenderer;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\Entity;
use PHPolygon\ECS\Serializer\AttributeSerializer;
use PHPolygon\ECS\World;
use PHPolygon\Geometry\SkinnedMeshData;
use PHPolygon\Geometry\SkinnedMeshRegistry;
use PHPolygon\Geometry\SphereMesh;
use PHPolygon\Math\Mat4;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\DrawSkinnedMesh;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\Command\SetFog;
use PHPolygon\Rendering\Command\SetPlanarMirror;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\System\PosePlayerSystem;
use PHPolygon\System\SkinnedMeshRendererSystem;
use PHPolygon\System\Transform3DSystem;

final class SkinnedMeshRendererSystemTest extends TestCase
{
    private World $world;
    private RenderCommandList $list;
    private SkinnedMeshRendererSystem $system;

    protected function setUp(): void
    {
        SkinnedMeshRegistry::clear();
        PoseLibrary::clear();
        PoseLibrary::registerRig('two', self::rig());
        PoseLibrary::registerClip('still', PoseClip::keyframes([[0.0, Pose::degrees(['arm' => [0, 0, 30]])]]));
        PoseLibrary::registerClip('wave', PoseClip::keyframes([
            [0.0, Pose::degrees(['arm' => [0, 0, 0]])],
            [1.0, Pose::degrees(['arm' => [0, 0, 80]])],
        ]));
        SkinnedMeshRegistry::register('body', self::skin(12), self::bounds());
        $this->world = new World();
        $this->list = new RenderCommandList();
        $this->world->addSystem(new PosePlayerSystem());
        $this->world->addSystem(new Transform3DSystem());
        $this->system = new SkinnedMeshRendererSystem($this->list);
        $this->world->addSystem($this->system);
    }

    protected function tearDown(): void
    {
        SkinnedMeshRegistry::clear();
        PoseLibrary::clear();
        putenv('PHPOLYGON_NO_CULL');
    }

    private static function rig(): PoseRig
    {
        return (new PoseRig())
            ->joint('root', null, new Vec3(0.0, 0.0, 0.0))
            ->joint('arm', 'root', new Vec3(0.0, 0.1, 0.0));
    }

    private static function skin(int $stacks): SkinnedMeshData
    {
        $mesh = SphereMesh::generate(0.5, $stacks, $stacks);
        $influences = [];
        for ($i = 0; $i < $mesh->vertexCount(); $i++) {
            $w = max(0.0, min(1.0, ($mesh->vertices[$i * 3 + 1] + 0.2) / 0.4));
            $influences[] = $w <= 0.0 ? ['root' => 1.0] : ($w >= 1.0 ? ['arm' => 1.0] : ['root' => 1.0 - $w, 'arm' => $w]);
        }

        return SkinnedMeshData::fromInfluences($mesh, $influences, self::rig());
    }

    /** @return array{min: array{0: float, 1: float, 2: float}, max: array{0: float, 1: float, 2: float}} */
    private static function bounds(): array
    {
        return ['min' => [-0.6, -0.6, -0.6], 'max' => [0.6, 0.6, 0.6]];
    }

    private function figure(float $x, float $z, ?string $clip = 'still', string $mesh = 'body'): Entity
    {
        $e = $this->world->createEntity();
        $e->attach(new Transform3D(position: new Vec3($x, 0.0, $z)));
        $e->attach(new SkinnedMeshRenderer($mesh, 'skin'));
        if ($clip !== null) {
            $e->attach(new PosePlayer('two', [], $clip));
        }

        return $e;
    }

    private function sun(): void
    {
        $this->world->createEntity()->attach(new DirectionalLight(
            direction: new Vec3(0.0, -1.0, 0.0),
            color: new Color(1.0, 1.0, 1.0),
            intensity: 1.0,
        ));
    }

    private static function camera(float $z = 0.0): SetCamera
    {
        return new SetCamera(
            Mat4::lookAt(new Vec3(0.0, 0.0, $z), new Vec3(0.0, 0.0, $z - 1.0), new Vec3(0.0, 1.0, 0.0)),
            Mat4::perspective(deg2rad(60.0), 1.0, 0.1, 500.0),
        );
    }

    /**
     * @param list<object> $extra
     * @return list<DrawSkinnedMesh>
     */
    private function frame(float $dt = 0.0, array $extra = [], float $cameraZ = 0.0): array
    {
        $this->world->update($dt);
        $this->list->clear();
        $this->list->add(self::camera($cameraZ));
        foreach ($extra as $cmd) {
            $this->list->add($cmd);
        }
        $this->world->render();
        $out = [];
        foreach ($this->list->getCommands() as $cmd) {
            if ($cmd instanceof DrawSkinnedMesh) {
                $out[] = $cmd;
            }
        }

        return $out;
    }

    public function testWithoutAComponentTheCommandListIsUntouched(): void
    {
        $this->world->createEntity()->attach(new Transform3D());
        $this->list->add(self::camera());
        $before = $this->list->getCommands();
        $this->system->render($this->world);

        self::assertSame($before, $this->list->getCommands());
    }

    public function testFiguresInTheSamePoseShareOnePaletteAndOneCommand(): void
    {
        $this->figure(-1.0, -6.0);
        $this->figure(1.0, -6.0);
        $draws = $this->frame();

        self::assertCount(1, $draws);
        self::assertCount(2, $draws[0]->models);
        self::assertCount(1, $draws[0]->palettes);
        self::assertSame([0, 0], $draws[0]->paletteIndex);
        $skin = SkinnedMeshRegistry::get('body');
        self::assertNotNull($skin);
        $expected = SkinnedMeshData::packPalette($skin->palette(self::rig(), Pose::degrees(['arm' => [0, 0, 30]])->raw()));
        self::assertSame($expected, $draws[0]->palettes[0]);
        self::assertSame(1, $this->system->stats()['solved']);
    }

    public function testDifferentPosesGetTheirOwnPalettes(): void
    {
        $this->figure(-1.0, -6.0, 'still');
        $this->figure(1.0, -6.0, 'wave');
        $draws = $this->frame(0.25);

        self::assertCount(1, $draws);
        self::assertCount(2, $draws[0]->palettes);
        self::assertSame([0, 1], $draws[0]->paletteIndex);
    }

    public function testPosesThatDifferOnlyInATranslationGetTheirOwnPalettes(): void
    {
        PoseLibrary::registerClip('slide', PoseClip::keyframes([[0.0, Pose::degrees([], translations: ['arm' => new Vec3(0.0, 0.2, 0.0)])]]));
        PoseLibrary::registerClip('rest', PoseClip::keyframes([[0.0, new Pose()]]));
        $this->figure(-1.0, -6.0, 'slide');
        $this->figure(1.0, -6.0, 'rest');
        $draws = $this->frame();

        self::assertCount(2, $draws[0]->palettes);
        self::assertNotSame($draws[0]->palettes[0], $draws[0]->palettes[1]);
    }

    public function testAnUnchangedPoseIsNotSolvedAgainAndSendsNoPreviousPalettes(): void
    {
        $this->figure(0.0, -6.0);
        $first = $this->frame(0.1);
        $second = $this->frame(0.1);

        self::assertSame(0, $this->system->stats()['solved']);
        self::assertSame($first[0]->palettes, $second[0]->palettes);
        self::assertSame([], $second[0]->prevPalettes);
    }

    public function testAMovingPoseSendsLastFramesPalettes(): void
    {
        $this->figure(0.0, -6.0, 'wave');
        $first = $this->frame(0.1);
        $second = $this->frame(0.1);

        self::assertNotSame($first[0]->palettes[0], $second[0]->palettes[0]);
        self::assertSame($first[0]->palettes, $second[0]->prevPalettes);
    }

    public function testFiguresThatShareAPoseNowButNotBeforeKeepSeparateSlots(): void
    {
        $this->figure(-1.0, -6.0, 'still');
        $other = $this->figure(1.0, -6.0, 'wave');
        $this->frame(0.25);
        $this->world->getComponent($other->id, PosePlayer::class)->play('still', blend: 0.0);
        $draws = $this->frame(0.1);

        self::assertCount(2, $draws[0]->palettes);
        self::assertSame($draws[0]->palettes[0], $draws[0]->palettes[1]);
        self::assertNotSame($draws[0]->prevPalettes[0], $draws[0]->prevPalettes[1]);
    }

    public function testAnotherEntitysPosePlayerPosesTheFigure(): void
    {
        $driver = $this->world->createEntity();
        $driver->attach(new PosePlayer('two', [], 'still'));
        $e = $this->figure(0.0, -6.0, null);
        $this->world->getComponent($e->id, SkinnedMeshRenderer::class)->poseEntityId = $driver->id;
        $posed = $this->frame();
        $this->world->getComponent($e->id, SkinnedMeshRenderer::class)->poseEntityId = null;
        $bind = $this->frame();

        self::assertNotSame($posed[0]->palettes[0], $bind[0]->palettes[0]);
        self::assertSame(SkinnedMeshData::packPalette([
            1.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 0.0, 1.0,
            1.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 0.0, 1.0,
        ]), $bind[0]->palettes[0]);
    }

    public function testAGivenPaletteWinsAndMustFitTheMesh(): void
    {
        $e = $this->figure(0.0, -6.0);
        $component = $this->world->getComponent($e->id, SkinnedMeshRenderer::class);
        $palette = array_fill(0, 32, 0.25);
        $component->setPalette($palette);
        self::assertSame(SkinnedMeshData::packPalette($palette), $this->frame()[0]->palettes[0]);

        $component->setPalette(array_fill(0, 16, 0.25));
        $this->expectException(\InvalidArgumentException::class);
        $this->frame();
    }

    public function testPartsShareThePaletteAndKeepTheirOwnShadowFlag(): void
    {
        SkinnedMeshRegistry::register('hat', self::skin(6), self::bounds());
        $e = $this->figure(0.0, -6.0);
        $this->world->getComponent($e->id, SkinnedMeshRenderer::class)->addPart('hat', 'cloth', castShadows: false);
        $draws = $this->frame();

        self::assertSame(['body', 'hat'], array_map(static fn (DrawSkinnedMesh $d): string => $d->meshId, $draws));
        self::assertSame([true, false], array_map(static fn (DrawSkinnedMesh $d): bool => $d->castShadows, $draws));
        self::assertSame($draws[0]->palettes, $draws[1]->palettes);
        self::assertSame($draws[0]->sphere, $draws[1]->sphere);
        self::assertSame(1, $this->system->stats()['solved']);
    }

    public function testAFigureOutOfViewIsNotDrawnWithoutASun(): void
    {
        $this->figure(0.0, 8.0);

        self::assertSame([], $this->frame());
        self::assertSame(1, $this->system->stats()['culled']);
        self::assertSame(0, $this->system->stats()['solved']);
    }

    public function testAnOffScreenCasterIsEmittedShadowOnly(): void
    {
        $this->sun();
        $caster = $this->figure(0.0, 8.0);
        $draws = $this->frame();

        self::assertCount(1, $draws);
        self::assertTrue($draws[0]->shadowOnly);
        self::assertTrue($draws[0]->castShadows);

        $this->world->getComponent($caster->id, SkinnedMeshRenderer::class)->castShadows = false;
        self::assertSame([], $this->frame());
    }

    public function testAMirrorSeesAFigureBehindTheCamera(): void
    {
        $this->figure(0.0, 6.0);
        $draws = $this->frame(extra: [new SetPlanarMirror(new Vec3(0.0, 0.0, -10.0), new Vec3(0.0, 0.0, 1.0), new Vec3(1.0, 0.0, 0.0), 20.0, 20.0)]);

        self::assertCount(1, $draws);
        self::assertTrue($draws[0]->shadowOnly);
        self::assertFalse($draws[0]->castShadows);
    }

    public function testHiddenFromTheMainCameraIsShadowOnly(): void
    {
        $e = $this->figure(0.0, -6.0);
        $this->world->getComponent($e->id, SkinnedMeshRenderer::class)->hiddenFromMainCamera = true;

        self::assertTrue($this->frame()[0]->shadowOnly);
    }

    public function testInvisibleAndDormantFiguresAreSkipped(): void
    {
        $a = $this->figure(0.0, -6.0);
        $this->world->getComponent($a->id, SkinnedMeshRenderer::class)->visible = false;
        $b = $this->figure(1.0, -6.0);
        $this->world->setEntityDormant($b->id, true);

        self::assertSame([], $this->frame());
    }

    public function testTheFogFarCapsTheView(): void
    {
        $this->figure(0.0, -30.0);

        self::assertSame([], $this->frame(extra: [new SetFog(new Color(0.0, 0.0, 0.0), 5.0, 10.0)]));
        self::assertCount(1, $this->frame(extra: [new SetFog(new Color(0.0, 0.0, 0.0), 5.0, 40.0)]));
    }

    public function testNoCullDrawsEverything(): void
    {
        $this->figure(0.0, 8.0);
        putenv('PHPOLYGON_NO_CULL=1');

        self::assertCount(1, $this->frame());
    }

    public function testATinyDistantFigureIsDroppedByScreenSize(): void
    {
        $this->figure(0.0, -400.0);

        self::assertSame([], $this->frame());
    }

    private function registerLods(): void
    {
        SkinnedMeshRegistry::register('body_l1', self::skin(8));
        SkinnedMeshRegistry::register('body_l2', self::skin(6));
        SkinnedMeshRegistry::registerLods('body', [[10.0, 'body_l1'], [30.0, 'body_l2']]);
    }

    public function testLodLevelsFollowTheCameraDistance(): void
    {
        $this->registerLods();
        $this->figure(0.0, -5.0);
        $this->figure(0.0, -15.0);
        $this->figure(0.0, -16.0);
        $this->figure(0.0, -40.0);
        $draws = $this->frame();

        $count = [];
        foreach ($draws as $d) {
            $count[$d->meshId] = count($d->models);
        }
        self::assertSame(['body' => 1, 'body_l1' => 2, 'body_l2' => 1], $count);
    }

    public function testAStepBackNeedsTheHysteresisMargin(): void
    {
        $this->registerLods();
        $this->system->lodHysteresis = 0.1;
        $this->figure(0.0, -20.0);
        self::assertSame('body_l1', $this->frame(cameraZ: 0.0)[0]->meshId);
        self::assertSame('body_l1', $this->frame(cameraZ: -10.5)[0]->meshId, '9.5 m is inside the margin');
        self::assertSame('body', $this->frame(cameraZ: -11.5)[0]->meshId);
        self::assertSame('body', $this->frame(cameraZ: -10.2)[0]->meshId, '9.8 m going out: not yet at the step');
        self::assertSame('body_l1', $this->frame(cameraZ: -9.9)[0]->meshId);
    }

    public function testTheDistanceScaleChoosesCoarserSooner(): void
    {
        $this->registerLods();
        $this->system->lodDistanceScale = 3.0;
        $this->figure(0.0, -5.0);

        self::assertSame('body_l1', $this->frame()[0]->meshId);
    }

    public function testANullStepDropsThePart(): void
    {
        SkinnedMeshRegistry::register('lash', self::skin(6), self::bounds());
        SkinnedMeshRegistry::registerLods('lash', [[8.0, null]]);
        $e = $this->figure(0.0, -12.0);
        $this->world->getComponent($e->id, SkinnedMeshRenderer::class)->addPart('lash', 'hair');

        self::assertSame(['body'], array_map(static fn (DrawSkinnedMesh $d): string => $d->meshId, $this->frame()));
        self::assertCount(2, $this->frame(cameraZ: -8.0));
    }

    public function testAShadowLodOffsetCastsThroughACoarserProxy(): void
    {
        $this->registerLods();
        $this->system->shadowLodOffset = 1;
        $this->figure(0.0, -5.0);
        $draws = $this->frame();

        self::assertCount(2, $draws);
        self::assertSame(['body', false, false], [$draws[0]->meshId, $draws[0]->castShadows, $draws[0]->shadowOnly]);
        self::assertSame(['body_l1', true, true, 0], [$draws[1]->meshId, $draws[1]->castShadows, $draws[1]->shadowOnly, $draws[1]->layers]);
    }

    public function testLodStepsAreValidated(): void
    {
        $other = (new PoseRig())->joint('root', null, new Vec3(0.0, 0.0, 0.0));
        $mesh = SphereMesh::generate(0.5, 4, 4);
        SkinnedMeshRegistry::register('other', SkinnedMeshData::fromInfluences($mesh, array_fill(0, $mesh->vertexCount(), ['root' => 1.0]), $other));
        foreach ([[[5.0, 'missing']], [[5.0, 'other']], [[5.0, null], [5.0, null]], [[0.0, null]]] as $steps) {
            try {
                SkinnedMeshRegistry::registerLods('body', $steps);
                self::fail('accepted ' . var_export($steps, true));
            } catch (\InvalidArgumentException) {
                self::assertFalse(SkinnedMeshRegistry::hasLods('body'));
            }
        }
    }

    public function testAFigureThatWasNotDrawnHasNoLastFrame(): void
    {
        $e = $this->figure(0.0, -6.0, 'wave');
        $this->frame(0.1);
        $this->world->getComponent($e->id, SkinnedMeshRenderer::class)->visible = false;
        self::assertSame([], $this->frame(0.1));
        $this->world->getComponent($e->id, SkinnedMeshRenderer::class)->visible = true;
        $draws = $this->frame(0.1);

        self::assertSame([], $draws[0]->prevPalettes, 'a frames-old palette is not last frame\'s');
        self::assertNotSame([], $this->frame(0.1)[0]->prevPalettes);
    }

    public function testTheComponentSerialises(): void
    {
        $component = (new SkinnedMeshRenderer('body', 'skin', false, 7))->addPart('hat', 'cloth', false);
        $component->setPalette(array_fill(0, 32, 0.5));
        $serializer = new AttributeSerializer();
        $restored = $serializer->fromArray($serializer->toArray($component), SkinnedMeshRenderer::class);

        self::assertInstanceOf(SkinnedMeshRenderer::class, $restored);
        self::assertSame($component->parts, $restored->parts);
        self::assertSame(7, $restored->poseEntityId);
        self::assertFalse($restored->castShadows);
        self::assertNull($restored->palette(), 'the palette is runtime state');
    }
}
