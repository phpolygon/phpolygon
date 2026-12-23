<?php

declare(strict_types=1);

namespace PHPolygon\Tests\System;

use PHPolygon\Component\Camera3DComponent;
use PHPolygon\Component\DirectionalLight;
use PHPolygon\Component\MeshRenderer;
use PHPolygon\Component\Transform3D;
use PHPolygon\ECS\Entity;
use PHPolygon\ECS\World;
use PHPolygon\Engine;
use PHPolygon\EngineConfig;
use PHPolygon\Geometry\BoxMesh;
use PHPolygon\Geometry\MeshRegistry;
use PHPolygon\Math\Quaternion;
use PHPolygon\Math\Vec3;
use PHPolygon\Rendering\Color;
use PHPolygon\Rendering\Command\SetCamera;
use PHPolygon\Rendering\RenderCommandList;
use PHPolygon\System\Camera3DSystem;
use PHPolygon\System\Transform3DSystem;
use PHPolygon\Visibility\OcclusionSource;
use PHPolygon\Visibility\VisibilityService;
use PHPUnit\Framework\TestCase;

/**
 * A still camera keeps its matrices: the visibility service memoizes the view by
 * matrix instance identity, so a fresh pair of equal matrices every frame made it
 * classify the whole scene again for nothing.
 */
final class Camera3DSystemRestTest extends TestCase
{
    protected function setUp(): void
    {
        putenv('PHPOLYGON_CAMERA_REST');
        putenv('PHPOLYGON_NO_CAMERA_INTERP');
    }

    protected function tearDown(): void
    {
        putenv('PHPOLYGON_CAMERA_REST');
    }

    private function camera(World $world, Vec3 $pos): Entity
    {
        $e = $world->createEntity();
        $e->attach(new Transform3D(position: $pos));
        $e->attach(new Camera3DComponent(active: true));
        return $e;
    }

    private function move(Entity $e, Vec3 $pos): void
    {
        $t = $e->get(Transform3D::class);
        $t->position = $pos;
        $t->worldMatrix = $t->getLocalMatrix();
    }

    /** One tick plus one render; the SetCamera of that frame. */
    private function frame(Camera3DSystem $sys, World $world, RenderCommandList $list, Engine $engine, float $alpha = 1.0): SetCamera
    {
        $list->clear();
        $engine->renderInterpolation = $alpha;
        $sys->update($world, 1.0 / 60.0);
        $sys->render($world);
        $cams = $list->ofType(SetCamera::class);
        self::assertCount(1, $cams);
        return $cams[0];
    }

    public function testStillCameraKeepsMatrixInstancesAndHitsTheVisibilityMemo(): void
    {
        $engine = new Engine(new EngineConfig(headless: true));
        $world = new World();
        $list = new RenderCommandList();
        $sys = new Camera3DSystem($list, 800, 600, null, $engine);
        $this->camera($world, new Vec3(1.0, 2.0, 3.0));

        $first = $this->frame($sys, $world, $list, $engine);
        $second = $this->frame($sys, $world, $list, $engine);
        $third = $this->frame($sys, $world, $list, $engine);

        self::assertSame($first->viewMatrix, $second->viewMatrix);
        self::assertSame($first->projectionMatrix, $third->projectionMatrix);
        self::assertTrue($first->cut);
        self::assertFalse($second->cut);

        $stats = VisibilityService::forWorld($world)->memoStats();
        self::assertSame(1, $stats['viewMisses'], 'a still camera classifies once');
    }

    public function testMovingCameraGetsFreshMatricesEveryFrame(): void
    {
        $engine = new Engine(new EngineConfig(headless: true));
        $world = new World();
        $list = new RenderCommandList();
        $sys = new Camera3DSystem($list, 800, 600, null, $engine);
        $cam = $this->camera($world, new Vec3(0.0, 2.0, 0.0));

        $a = $this->frame($sys, $world, $list, $engine);
        $this->move($cam, new Vec3(0.5, 2.0, 0.0));
        $b = $this->frame($sys, $world, $list, $engine);

        self::assertNotSame($a->viewMatrix, $b->viewMatrix);
        self::assertNotEquals($a->viewMatrix->toArray(), $b->viewMatrix->toArray());
    }

    public function testStillCameraBetweenTicksStillMatches(): void
    {
        // Render frames between two ticks of a camera that does not move: the
        // interpolation alpha changes, the pose does not.
        $engine = new Engine(new EngineConfig(headless: true));
        $world = new World();
        $list = new RenderCommandList();
        $sys = new Camera3DSystem($list, 800, 600, null, $engine);
        $e = $this->camera($world, new Vec3(4.0, 2.0, 1.0));
        $e->get(Transform3D::class)->rotation = Quaternion::fromEuler(0.1, 0.7, 0.0);

        $a = $this->frame($sys, $world, $list, $engine, 0.0);
        $list->clear();
        $engine->renderInterpolation = 0.37;
        $sys->render($world);
        $b = $list->ofType(SetCamera::class)[0];

        self::assertSame($a->viewMatrix, $b->viewMatrix);
    }

    public function testFovAspectAndEyeOffsetChangesProduceNewMatrices(): void
    {
        $engine = new Engine(new EngineConfig(headless: true));
        $world = new World();
        $list = new RenderCommandList();
        $sys = new Camera3DSystem($list, 800, 600, null, $engine);
        $cam = $this->camera($world, new Vec3(0.0, 2.0, 0.0));

        $a = $this->frame($sys, $world, $list, $engine);
        $cam->get(Camera3DComponent::class)->fov = 40.0;
        $b = $this->frame($sys, $world, $list, $engine);
        self::assertSame($a->viewMatrix, $b->viewMatrix);
        self::assertNotSame($a->projectionMatrix, $b->projectionMatrix);

        $sys->setViewport(1024, 600);
        $c = $this->frame($sys, $world, $list, $engine);
        self::assertNotSame($b->projectionMatrix, $c->projectionMatrix);

        $cam->get(Camera3DComponent::class)->eyeOffset = new Vec3(0.0, 0.5, 0.0);
        $d = $this->frame($sys, $world, $list, $engine);
        self::assertNotSame($c->viewMatrix, $d->viewMatrix);
        self::assertNotEquals($c->viewMatrix->toArray(), $d->viewMatrix->toArray());
    }

    public function testAnEntityMovingIntoViewUnderAStillCameraIsSeen(): void
    {
        // Through the real path: Transform3DSystem drains the move, the index version moves, the memo misses.
        MeshRegistry::clear();
        MeshRegistry::register('box', BoxMesh::generate(1.0, 1.0, 1.0));
        $engine = new Engine(new EngineConfig(headless: true));
        $world = new World();
        $list = new RenderCommandList();
        $t3 = new Transform3DSystem();
        $world->addSystem($t3);
        $sys = new Camera3DSystem($list, 800, 600, null, $engine);
        $this->camera($world, new Vec3(0.0, 2.0, 0.0));
        $mesh = $world->createEntity();
        $mesh->attach(new Transform3D(position: new Vec3(0.0, 2.0, 500.0))); // behind the camera
        $mesh->attach(new MeshRenderer('box', 'm'));
        $vis = VisibilityService::forWorld($world);

        $t3->update($world, 1 / 60);
        $this->frame($sys, $world, $list, $engine);
        $this->frame($sys, $world, $list, $engine);
        self::assertFalse($vis->isVisible($mesh->id));
        self::assertSame(1, $vis->memoStats()['viewMisses']);

        $mesh->get(Transform3D::class)->position = new Vec3(0.0, 2.0, -5.0);
        $t3->update($world, 1 / 60);
        $this->frame($sys, $world, $list, $engine);
        self::assertTrue($vis->isVisible($mesh->id), 'the entity that moved in front of a still camera is seen at once');
    }

    public function testAWokenShadowCasterIsSeenUnderAStillCameraWithoutInvalidate(): void
    {
        MeshRegistry::clear();
        MeshRegistry::register('box', BoxMesh::generate(1.0, 1.0, 1.0));
        $engine = new Engine(new EngineConfig(headless: true));
        $world = new World();
        $list = new RenderCommandList();
        $sys = new Camera3DSystem($list, 800, 600, null, $engine);
        $this->camera($world, new Vec3(0.0, 2.0, 0.0));
        $world->createEntity()->attach(new DirectionalLight(direction: new Vec3(0.0, -1.0, 0.0), color: new Color(1.0, 1.0, 1.0), intensity: 1.0));
        $caster = $world->createEntity();
        $caster->attach(new Transform3D(position: new Vec3(0.0, 2.0, 10.0))); // behind the camera
        $caster->attach(new MeshRenderer('box', 'm'));
        $world->setEntityDormant($caster->id, true);
        $vis = VisibilityService::forWorld($world);

        $this->frame($sys, $world, $list, $engine);
        $this->frame($sys, $world, $list, $engine);
        self::assertSame([], $vis->shadowOnlyEntities());

        $world->setEntityDormant($caster->id, false);
        $this->frame($sys, $world, $list, $engine);
        self::assertSame([$caster->id], $vis->shadowOnlyEntities());
    }

    public function testAnOccluderKeepsFreshMatricesEveryFrame(): void
    {
        $engine = new Engine(new EngineConfig(headless: true));
        $world = new World();
        $list = new RenderCommandList();
        $sys = new Camera3DSystem($list, 800, 600, null, $engine);
        $this->camera($world, new Vec3(1.0, 2.0, 3.0));
        VisibilityService::forWorld($world)->setOcclusionSource(new class implements OcclusionSource {
            public function occludes(float $x, float $y, float $z, float $radius): bool
            {
                return false;
            }
        });

        $a = $this->frame($sys, $world, $list, $engine);
        $b = $this->frame($sys, $world, $list, $engine);

        self::assertNotSame($a->viewMatrix, $b->viewMatrix);
        self::assertSame($a->viewMatrix->toArray(), $b->viewMatrix->toArray());
    }
    public function testRestCanBeSwitchedOff(): void
    {
        putenv('PHPOLYGON_CAMERA_REST=0');
        $engine = new Engine(new EngineConfig(headless: true));
        $world = new World();
        $list = new RenderCommandList();
        $sys = new Camera3DSystem($list, 800, 600, null, $engine);
        $this->camera($world, new Vec3(1.0, 2.0, 3.0));

        $a = $this->frame($sys, $world, $list, $engine);
        $b = $this->frame($sys, $world, $list, $engine);

        self::assertNotSame($a->viewMatrix, $b->viewMatrix);
        self::assertSame($a->viewMatrix->toArray(), $b->viewMatrix->toArray());
    }
}
